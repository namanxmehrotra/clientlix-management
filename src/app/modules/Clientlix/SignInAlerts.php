<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\Config;
use Clientlix\InformationException;
use Symfony\Component\Intl\Countries;

/**
 * New sign-in alerts (Security → Settings → Sign-in, "Email a sign-in from a new place"; staff and clients by default).
 *
 * - After a whole sign-in (SignInHistory::started()), a login that has signed in before but never from this country
 *   and network (or, where those are not known, this address) in SignInHistory::KNOWN_DAYS gets an email at once:
 *   when, the address, country, network and browser, and a "This wasn't me" button.
 * - The button opens a page (signin-not-me) that asks once more; its form locks the login (lock()): every session of
 *   the login ends, its password is replaced by a random one (so the trusted-browser cookies stop working too), a
 *   staff member's API key is renewed, and a password reset email goes out. Staff locks are emailed to every Super
 *   Administrator. A GET never locks: mail scanners open links.
 * - The link works for LINK_DAYS and names the sign-in; signed with info.salt.
 * - At most MAX_PER_HOUR alerts an hour per login. Every alert and lock goes in the audit log.
 */
final class SignInAlerts
{
    public const MODES = ['off', 'staff', 'clients', 'both'];
    public const LINK_DAYS = 7;
    public const MAX_PER_HOUR = 3;
    private const TEMPLATES = ['staff' => 'mod_staff_clientlix_signin_new', 'client' => 'mod_client_clientlix_signin_new'];
    private const LOCKED_TEMPLATE = 'mod_staff_clientlix_account_locked';

    /** Tests send no email: the last alert is kept here instead when set. */
    public static ?\Closure $mailer = null;

    /** Tests build the lock link without the URL service: fn (string $kind, string $token): string. */
    public static ?\Closure $linker = null;

    /** The saved mode: both unless saved otherwise. */
    public static function mode(\Pimple\Container $di): string
    {
        $saved = SignInSecurity::state($di)['new_alert'] ?? 'both';

        return in_array($saved, self::MODES, true) ? (string) $saved : 'both';
    }

    public static function on(\Pimple\Container $di, string $area): bool
    {
        $mode = self::mode($di);

        return $mode === 'both' || ($area === 'staff' ? $mode === 'staff' : $mode === 'clients');
    }

    /**
     * SignInHistory::started(): the sign-in of row $rowId in $table (activity_admin_history or activity_client_history)
     * just finished. Never throws.
     */
    public static function afterSignIn(\Pimple\Container $di, string $table, int $rowId, ?int $userId): void
    {
        try {
            $staff = $table === 'activity_admin_history';
            if (!self::on($di, $staff ? 'staff' : 'client')) {
                return;
            }
            $db = $di['em']->getConnection();
            $row = $db->fetchAssociative("SELECT * FROM {$table} WHERE id = ?", [$rowId]);
            if ($row === false) {
                return;
            }
            [$kind, $id] = $staff ? ['staff', (int) $row['admin_id']] : ($userId !== null ? ['user', $userId] : ['client', (int) $row['client_id']]);
            if ($kind === 'client' && SignInSecurity::$newClientId === $id) {
                return;
            }
            if (!self::isNewPlace($db, $table, $kind, $id, $row)) {
                return;
            }
            $login = self::login($di, $kind, $id);
            if ($login === null || self::recentAlerts($di, $kind, $id) >= self::MAX_PER_HOUR) {
                return;
            }
            $sent = true;
            try {
                self::send($di, $kind, $id, $login, $row);
            } catch (\Throwable $e) {
                $sent = false;
                $di['logger']->setChannel('email')->error('Clientlix: the new sign-in email to %s could not be sent: %s', $login['email'], $e->getMessage());
            }
            AuditLog::write($di, 'account.new_place', [
                'subject_type' => $kind, 'subject_id' => $id, 'subject' => $login['email'],
                'actor' => ['type' => $kind, 'id' => $id, 'name' => $login['email']],
                'ip' => $row['ip'] ?? null,
                'details' => array_filter(['network' => $row['network'] ?? null, 'browser' => $row['browser'] ?? null]) + ['email' => $sent ? 'sent' : 'could not be sent'],
            ]);
        } catch (\Throwable $e) {
            $di['logger']->setChannel('security')->error('Clientlix: the new sign-in alert failed: %s', $e->getMessage());
        }
    }

    /**
     * Whether the sign-in in $row is from a new place for the login: it signed in before (any time), and not from
     * this country and network in the last KNOWN_DAYS (this address when its network is not known).
     */
    public static function isNewPlace(\Doctrine\DBAL\Connection $db, string $table, string $kind, int $id, array $row): bool
    {
        [$where, $params] = match ($kind) {
            'staff' => ['admin_id = ?', [$id]],
            'user' => ['user_id = ?', [$id]],
            default => ['client_id = ? AND user_id IS NULL', [$id]],
        };
        $where .= ' AND id <> ?';
        $params[] = (int) $row['id'];
        if ($db->fetchOne("SELECT 1 FROM {$table} WHERE {$where} LIMIT 1", $params) === false) {
            return false;
        }
        $since = date('Y-m-d H:i:s', time() - SignInHistory::KNOWN_DAYS * 86400);
        if (($row['country'] ?? '') !== '' && ($row['country'] ?? null) !== null && ($row['asn'] ?? null) !== null) {
            return $db->fetchOne("SELECT 1 FROM {$table} WHERE {$where} AND country = ? AND asn = ? AND created_at > ? LIMIT 1", [...$params, $row['country'], $row['asn'], $since]) === false;
        }

        return $db->fetchOne("SELECT 1 FROM {$table} WHERE {$where} AND ip = ? AND created_at > ? LIMIT 1", [...$params, $row['ip'], $since]) === false;
    }

    /** The "This wasn't me" link token of a sign-in. */
    public static function token(string $kind, int $id, int $rowId, ?int $expires = null): string
    {
        $body = rtrim(strtr(base64_encode(json_encode([$kind, $id, $rowId, $expires ?? time() + self::LINK_DAYS * 86400])), '+/', '-_'), '=');

        return $body . '.' . self::sign($body);
    }

    /**
     * The sign-in a token names, or null when it is not valid or has expired.
     *
     * @return array{kind: string, id: int, row: int}|null
     */
    public static function read(mixed $token): ?array
    {
        if (!is_string($token) || strlen($token) > 400 || substr_count($token, '.') !== 1) {
            return null;
        }
        [$body, $mac] = explode('.', $token);
        if (!hash_equals(self::sign($body), $mac)) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($body, '-_', '+/'), true), true);
        if (!is_array($data) || count($data) !== 4 || !in_array($data[0], ['staff', 'client', 'user'], true) || !is_int($data[1]) || !is_int($data[2]) || !is_int($data[3]) || $data[3] < time()) {
            return null;
        }

        return ['kind' => $data[0], 'id' => $data[1], 'row' => $data[2]];
    }

    /** The confirmation page: what will happen to which login. */
    public static function describe(\Pimple\Container $di, mixed $token): array
    {
        $read = self::read($token) ?? throw new InformationException('This link is not valid or has expired. Sign in and change your password if you think someone else used your account.', null, 404);
        $login = self::login($di, $read['kind'], $read['id']) ?? throw new InformationException('This link is not valid or has expired.', null, 404);

        return ['kind' => $read['kind'], 'email' => SignInSecurity::maskEmail($login['email'])];
    }

    /**
     * "This wasn't me", confirmed: locks the login of the token. Signs it out everywhere (this browser too), replaces
     * its password, renews a staff API key and emails a password reset link.
     */
    public static function lock(\Pimple\Container $di, mixed $token, string $ip): array
    {
        $read = self::read($token) ?? throw new InformationException('This link is not valid or has expired.', null, 404);
        ['kind' => $kind, 'id' => $id] = $read;
        $login = self::login($di, $kind, $id) ?? throw new InformationException('This link is not valid or has expired.', null, 404);
        $db = $di['em']->getConnection();
        $random = $di['password']->hashIt(bin2hex(random_bytes(32)));
        $profile = $di['mod_service']('profile');
        switch ($kind) {
            case 'staff':
                $db->update('admin', ['pass' => $random, 'api_token' => bin2hex(random_bytes(32))], ['id' => $id]);
                $profile->invalidateSessions('admin', $id);
                self::sendStaffReset($di, $id, $ip);

                break;
            case 'user':
                $db->executeStatement('UPDATE client_user SET pass = ?, session_version = session_version + 1 WHERE id = ?', [$random, $id]);
                \Clientlix\Mod\Client\Users::requestReset($di, $login['email']);

                break;
            default:
                $db->update('client', ['pass' => $random], ['id' => $id]);
                $profile->invalidateSessions('client', $id);
                $client = $di['em']->getRepository(\Clientlix\Mod\Client\Entity\Client::class)->find($id);
                if ($client !== null) {
                    $di['em']->refresh($client);
                    $clients = $di['mod_service']('client');
                    $clients->sendPasswordResetRequestEmailForClient($client, $clients->createPasswordResetRequestForClient($client));
                }
        }
        // This browser too: it may be the one the alert was about.
        $session = $di['session'];
        $admin = $session->get('admin');
        $user = $session->get(\Clientlix\Mod\Client\Users::SESSION);
        if ($kind === 'staff' && is_array($admin) && (int) ($admin['id'] ?? 0) === $id) {
            $session->destroy('admin');
        } elseif ($kind === 'user' && is_array($user) && (int) ($user['user_id'] ?? 0) === $id) {
            $session->destroy('client');
        } elseif ($kind === 'client' && !is_array($user) && (int) $session->get('client_id') === $id) {
            $session->destroy('client');
        }
        AuditLog::write($di, 'account.locked', [
            'subject_type' => $kind, 'subject_id' => $id, 'subject' => $login['email'],
            'actor' => ['type' => 'guest', 'id' => null, 'name' => 'sign-in alert link'],
            'ip' => $ip, 'details' => ['sign_in' => $read['row']],
        ]);
        $di['logger']->setChannel('security')->warning('%s #%s locked from the new sign-in alert of sign-in #%s, from IP %s', $kind, $id, $read['row'], $ip);
        if ($kind === 'staff') {
            self::tellSuperAdmins($di, $login, $ip);
        }

        return ['kind' => $kind, 'email' => SignInSecurity::maskEmail($login['email'])];
    }

    private static function send(\Pimple\Container $di, string $kind, int $id, array $login, array $row): void
    {
        $area = $kind === 'staff' ? 'staff' : 'client';
        $token = self::token($kind, $id, (int) $row['id']);
        $url = match (true) {
            self::$linker !== null => (self::$linker)($kind, $token),
            $kind === 'staff' => \Clientlix\Site::within($di, \Clientlix\Site::primary(), static fn (): string => (string) $di['url']->link('signin-not-me', ['t' => $token])),
            default => (string) $di['url']->link('signin-not-me', ['t' => $token]),
        };
        $vars = [
            'name' => $login['name'],
            'signed_in_at' => (string) $row['created_at'],
            'ip' => (string) $row['ip'],
            'country' => ($row['country'] ?? '') !== '' && $row['country'] !== null && Countries::exists((string) $row['country']) ? Countries::getName((string) $row['country']) : '',
            'network' => (string) ($row['network'] ?? ''),
            'browser' => (string) ($row['browser'] ?? ''),
            'not_me_url' => $url,
            'c' => ['email' => $login['email']],
        ];
        if (self::$mailer !== null) {
            (self::$mailer)($area, $login, $vars);

            return;
        }
        $preview = ['name' => 'Example Name', 'signed_in_at' => '2026-01-15 09:30:00', 'ip' => '203.0.113.7', 'country' => 'Germany', 'network' => 'Example Telecom', 'browser' => 'Chrome on Windows', 'not_me_url' => 'https://example.com/signin-not-me?t=example', 'c' => ['email' => 'client@example.com']];
        $emails = $di['mod_service']('email');
        [$subject, $content] = $emails->renderTemplate(self::TEMPLATES[$area], $vars, $preview, $login['timezone'] ?: null, $emails->recipientLocale($kind === 'staff' ? null : ($login['lang'] ?: null)));
        SignInSecurity::sendNow($di, $login['email'], $login['name'], $subject, $content, $area === 'client');
    }

    private static function tellSuperAdmins(\Pimple\Container $di, array $login, string $ip): void
    {
        try {
            $admins = $di['em']->getConnection()->fetchAllAssociative("SELECT a.email, a.name, a.timezone FROM admin a JOIN admin_group_member m ON m.admin_id = a.id JOIN admin_group g ON g.id = m.admin_group_id WHERE g.system_name = ? AND a.status = 'active' AND (a.system_name IS NULL OR a.system_name <> 'cron')", [\Clientlix\Mod\Staff\Entity\AdminGroup::SYSTEM_SUPER_ADMIN]);
            $emails = $di['mod_service']('email');
            $vars = ['login' => ['name' => $login['name'], 'email' => $login['email']], 'ip' => $ip, 'locked_at' => date('Y-m-d H:i:s'),
                'audit_url' => \Clientlix\Site::within($di, \Clientlix\Site::primary(), static fn (): string => (string) $di['url']->adminLink('security/audit'))];
            $preview = $vars + ['name' => 'Example Name', 'c' => ['email' => 'staff@example.com']];
            foreach ($admins as $admin) {
                if (self::$mailer !== null) {
                    (self::$mailer)('locked', $admin, $vars);

                    continue;
                }
                [$subject, $content] = $emails->renderTemplate(self::LOCKED_TEMPLATE, $vars + ['name' => (string) $admin['name'], 'c' => ['email' => (string) $admin['email']]], $preview, ((string) $admin['timezone']) ?: null, $emails->recipientLocale(null));
                SignInSecurity::sendNow($di, (string) $admin['email'], (string) $admin['name'], $subject, $content);
            }
        } catch (\Throwable $e) {
            $di['logger']->setChannel('email')->error('The staff account lock email could not be sent: ' . $e->getMessage());
        }
    }

    private static function sendStaffReset(\Pimple\Container $di, int $id, string $ip): void
    {
        $em = $di['em'];
        $admin = $em->getRepository(\Clientlix\Mod\Staff\Entity\Admin::class)->find($id);
        $hash = hash('sha256', random_bytes(32));
        if ($admin === null || !$em->getRepository(\Clientlix\Mod\Staff\Entity\AdminPasswordReset::class)->replaceReset($admin, $hash, $ip)) {
            return;
        }
        $di['mod_service']('email')->sendTemplate(['to_admin' => $id, 'code' => 'mod_staff_password_reset_request', 'hash' => $hash]);
    }

    /** @return array{email: string, name: string, timezone: string, lang: string}|null an active login */
    private static function login(\Pimple\Container $di, string $kind, int $id): ?array
    {
        $db = $di['em']->getConnection();
        $row = match ($kind) {
            'staff' => $db->fetchAssociative("SELECT email, name, timezone, '' AS lang FROM admin WHERE id = ? AND status = 'active'", [$id]),
            'user' => $db->fetchAssociative("SELECT email, TRIM(CONCAT(first_name, ' ', last_name)) AS name, '' AS timezone, lang FROM client_user WHERE id = ? AND status = 'active'", [$id]),
            default => $db->fetchAssociative("SELECT email, TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))) AS name, timezone, lang FROM client WHERE id = ? AND status = 'active'", [$id]),
        };
        if ($row === false || !is_string($row['email']) || $row['email'] === '') {
            return null;
        }

        return ['email' => $row['email'], 'name' => (string) $row['name'], 'timezone' => (string) ($row['timezone'] ?? ''), 'lang' => (string) ($row['lang'] ?? '')];
    }

    private static function recentAlerts(\Pimple\Container $di, string $kind, int $id): int
    {
        try {
            return (int) $di['em']->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . AuditLog::TABLE . ' WHERE event = ? AND subject_type = ? AND subject_id = ? AND created_at > ?', ['account.new_place', $kind, $id, date('Y-m-d H:i:s', time() - 3600)]);
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function sign(string $body): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $body, 'clientlix-not-me|' . (string) Config::getProperty('info.salt', ''), true)), '+/', '-_'), '=');
    }
}
