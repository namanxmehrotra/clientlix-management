<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\Config;
use Clientlix\InformationException;

/**
 * Security → Audit log: who did what to accounts, sign-ins and security settings, and from where.
 *
 * - One row per event (mod_clientlix_audit_log): when, the event code (EVENTS), who did it (staff, client, an
 *   authorized user, a guest or the system), whom or what it was about, the address and its country, and details.
 * - Rows are chained: each row's hash covers its own fields and the hash of the row before it, so a row changed or
 *   removed in the database (other than the oldest ones the retention removes) shows up in verify().
 * - Never throws into the action it records: a failed write is logged and the action goes on.
 * - Kept for security.audit_days in config.php (DAYS by default); cron removes older rows (prune()).
 * - Only Super Administrators can read, export and set it (Api\Admin audit_*).
 * - No secret goes in: no password, code, PIN, token or setting value; settings changes name the section only.
 */
final class AuditLog
{
    public const TABLE = 'mod_clientlix_audit_log';
    public const DAYS = 365;
    public const MAX_DAYS = 3650;
    /** Clientlix (Phase 10, #66): CERT-In's directions of 28 April 2022 ask for ICT logs kept 180 days in India. */
    public const CERT_IN_DAYS = 180;
    public const PER_PAGE = 50;
    public const EXPORT_LIMIT = 50000;
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
    private const LOCK = 'clientlix_audit_log';

    /** Event codes and their names (translated on the page). */
    public const EVENTS = [
        'staff.signin' => 'Staff signed in',
        'staff.signin_failed' => 'Staff sign-in failed',
        'staff.password_changed' => 'Staff changed their password',
        'staff.password_reset' => 'Staff password reset by email',
        'staff.password_set' => 'Staff password set by another staff member',
        'staff.created' => 'Staff member added',
        'staff.updated' => 'Staff member changed',
        'staff.deleted' => 'Staff member deleted',
        'staff.api_key' => 'Staff API key renewed',
        'staff.session_ended' => 'Staff session ended',
        'client.signin' => 'Client signed in',
        'client.signin_failed' => 'Client sign-in failed',
        'client.signup' => 'Client signed up',
        'client.password_changed' => 'Client changed their password',
        'client.password_reset' => 'Client password reset by email',
        'client.password_set' => 'Client password set by staff',
        'client.login_as' => 'Staff signed in as a client',
        'client.deleted' => 'Client deleted',
        'client.session_ended' => 'Client session ended',
        'account.second_factor' => 'Two-factor sign-in or passkey changed',
        'account.new_place' => 'Sign-in from a new place (alert sent)',
        'account.locked' => 'Account locked from a sign-in alert',
        'sessions.ended' => 'Sessions signed out',
        'settings.signin' => 'Sign-in security changed',
        'settings.security' => 'Security settings changed',
        'settings.system' => 'Settings changed',
        'extension.installed' => 'Extension installed',
        'extension.uninstalled' => 'Extension uninstalled',
        'extension.activated' => 'Extension switched on',
        'extension.deactivated' => 'Extension switched off',
        'extension.settings' => 'Extension settings changed',
        'system.updated' => 'Clientlix updated',
        // Clientlix (Phase 8, #1704).
        'system.restored' => 'Database restored from a backup',
        'system.rolled_back' => 'Update rolled back',
        // Clientlix (Phase 10, #68).
        'security.step_up' => 'Confirmed identity for a risky action',
        'audit.settings' => 'Audit log settings changed',
        'audit.exported' => 'Audit log exported',
    ];

    /** Tests set the clock. */
    public static ?\Closure $now = null;

    /** The connections whose table was checked in this process. */
    private static array $ready = [];

    /**
     * Records one event. $what: subject_type (staff, client, user, ext, setting), subject_id, subject (a name or
     * email), details (a small array, no secrets), actor (['type', 'id', 'name'] when it is not the signed-in login,
     * e.g. a guest's failed sign-in), ip (when not this request's).
     */
    public static function write(\Pimple\Container $di, string $event, array $what = []): void
    {
        try {
            if (!isset(self::EVENTS[$event])) {
                throw new \InvalidArgumentException('Unknown audit event ' . $event);
            }
            $db = $di['em']->getConnection();
            $actor = $what['actor'] ?? self::actor($di);
            $ip = $what['ip'] ?? self::ip($di);
            $row = [
                'created_at' => date('Y-m-d H:i:s', self::$now !== null ? (self::$now)() : time()),
                'area' => self::area($event, (string) $actor['type']),
                'event' => $event,
                'actor_type' => (string) $actor['type'],
                'actor_id' => isset($actor['id']) ? (int) $actor['id'] : null,
                'actor' => self::cut($actor['name'] ?? null),
                'subject_type' => isset($what['subject_type']) ? (string) $what['subject_type'] : null,
                'subject_id' => isset($what['subject_id']) ? (int) $what['subject_id'] : null,
                'subject' => self::cut($what['subject'] ?? null),
                'ip' => $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? \Clientlix\IpLogging::store($di, $ip) : null,
                'country' => null,
                'details' => isset($what['details']) && $what['details'] !== [] ? json_encode($what['details'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
            ];
            if ($row['ip'] !== null) {
                $row['country'] = SignInSecurity::countryOf($di, $row['ip']);
            }
            self::ensure($di);
            self::locked($db, static function () use ($db, $row): void {
                $prev = $db->fetchOne('SELECT hash FROM ' . self::TABLE . ' ORDER BY id DESC LIMIT 1');
                $row['prev_hash'] = is_string($prev) && $prev !== '' ? $prev : self::GENESIS;
                $row['hash'] = self::hash($row);
                $db->insert(self::TABLE, $row);
            });
        } catch (\Throwable $e) {
            try {
                $di['logger']->error('Clientlix: the audit log could not record %s: %s', $event, $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }

    /**
     * A page of the log, newest first. Filters: event (a code, or a prefix ending in "." such as "staff."), area,
     * q (actor, subject or address contains), from and to (Y-m-d), actor_type and actor_id, subject_type and subject_id.
     *
     * @return array{list: list<array>, total: int, page: int, pages: int, per_page: int}
     */
    public static function page(\Pimple\Container $di, array $filters, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        self::ensure($di);
        $db = $di['em']->getConnection();
        [$where, $params] = self::where($filters);
        $total = (int) $db->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE . $where, $params);
        $perPage = max(1, min(200, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $rows = $db->fetchAllAssociative('SELECT * FROM ' . self::TABLE . $where . ' ORDER BY id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage), $params);

        return ['list' => array_map(self::present(...), $rows), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
    }

    /** The rows of the filters as CSV (newest first, at most EXPORT_LIMIT), for the export button. */
    public static function csv(\Pimple\Container $di, array $filters): string
    {
        self::ensure($di);
        $db = $di['em']->getConnection();
        [$where, $params] = self::where($filters);
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['id', 'time', 'area', 'event', 'description', 'actor_type', 'actor_id', 'actor', 'subject_type', 'subject_id', 'subject', 'ip', 'country', 'details', 'hash'], ',', '"', '');
        foreach ($db->iterateAssociative('SELECT * FROM ' . self::TABLE . $where . ' ORDER BY id DESC LIMIT ' . self::EXPORT_LIMIT, $params) as $row) {
            fputcsv($out, array_map(self::csvCell(...), [$row['id'], $row['created_at'], $row['area'], $row['event'], self::EVENTS[$row['event']] ?? $row['event'], $row['actor_type'], $row['actor_id'], $row['actor'], $row['subject_type'], $row['subject_id'], $row['subject'], $row['ip'], $row['country'], $row['details'], $row['hash']]), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * Checks the chain from the oldest row kept: every row's hash matches its fields and the row before it.
     *
     * @return array{ok: bool, checked: int, broken_id: ?int, first_id: ?int, last_id: ?int}
     */
    public static function verify(\Pimple\Container $di): array
    {
        self::ensure($di);
        $db = $di['em']->getConnection();
        $checked = 0;
        $prev = null;
        $first = null;
        $last = null;
        foreach ($db->iterateAssociative('SELECT * FROM ' . self::TABLE . ' ORDER BY id') as $row) {
            $first ??= (int) $row['id'];
            // The oldest row kept starts the chain: the rows before it were removed by the retention.
            if (($prev !== null && $row['prev_hash'] !== $prev) || self::hash($row) !== $row['hash']) {
                return ['ok' => false, 'checked' => $checked, 'broken_id' => (int) $row['id'], 'first_id' => $first, 'last_id' => $last];
            }
            $prev = $row['hash'];
            $last = (int) $row['id'];
            ++$checked;
        }

        return ['ok' => true, 'checked' => $checked, 'broken_id' => null, 'first_id' => $first, 'last_id' => $last];
    }

    /** Cron: removes the rows older than days(). Returns how many. */
    public static function prune(\Pimple\Container $di): int
    {
        self::ensure($di);
        $db = $di['em']->getConnection();
        $before = date('Y-m-d H:i:s', (self::$now !== null ? (self::$now)() : time()) - self::days() * 86400);

        return self::locked($db, static fn (): int => (int) $db->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE created_at < ?', [$before]));
    }

    private static function ensure(\Pimple\Container $di): void
    {
        $db = $di['em']->getConnection();
        $id = spl_object_id($db);
        if (!isset(self::$ready[$id])) {
            if (!$db->createSchemaManager()->tablesExist([self::TABLE])) {
                $db->executeStatement(Service::tables()[self::TABLE]);
            }
            self::$ready[$id] = true;
        }
    }

    public static function days(): int
    {
        $days = (int) Config::getProperty('security.audit_days', self::DAYS);

        return $days >= 1 && $days <= self::MAX_DAYS ? max($days, self::CERT_IN_DAYS) : self::DAYS;
    }

    /** Audit log → Settings: how long rows are kept. */
    public static function saveDays(\Pimple\Container $di, mixed $days): int
    {
        $days = filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => self::CERT_IN_DAYS, 'max_range' => self::MAX_DAYS]]);
        if ($days === false) {
            throw new InformationException('Keep the audit log for :min to :max days (CERT-In asks for 180 days at least).', [':min' => self::CERT_IN_DAYS, ':max' => self::MAX_DAYS]);
        }
        $config = Config::getConfig();
        $config['security']['audit_days'] = $days;
        Config::setConfig($config, false);
        self::write($di, 'audit.settings', ['details' => ['days' => $days]]);

        return $days;
    }

    /**
     * Who is acting in this request: the signed-in staff member (also while signed in as a client), else the client
     * or its authorized user, else a guest; the system from cron and the console.
     *
     * @return array{type: string, id: ?int, name: ?string}
     */
    public static function actor(\Pimple\Container $di): array
    {
        if (PHP_SAPI === 'cli') {
            return ['type' => 'system', 'id' => null, 'name' => 'cron/console'];
        }
        try {
            $session = $di['session'];
            $admin = $session->get('admin');
            if (is_array($admin) && isset($admin['id'])) {
                return ['type' => 'staff', 'id' => (int) $admin['id'], 'name' => (string) ($admin['email'] ?? $admin['name'] ?? '')];
            }
            $user = $session->get(\Clientlix\Mod\Client\Users::SESSION);
            if (is_array($user) && isset($user['user_id'])) {
                $email = $di['em']->getConnection()->fetchOne('SELECT email FROM client_user WHERE id = ?', [(int) $user['user_id']]);

                return ['type' => 'user', 'id' => (int) $user['user_id'], 'name' => is_string($email) ? $email : null];
            }
            $client = $session->get('client_id');
            if (is_int($client) || ctype_digit((string) $client)) {
                return ['type' => 'client', 'id' => (int) $client, 'name' => self::clientEmail($di, (int) $client)];
            }
        } catch (\Throwable) {
        }

        return ['type' => 'guest', 'id' => null, 'name' => null];
    }

    public static function staffEmail(\Pimple\Container $di, int $id): ?string
    {
        try {
            $email = $di['em']->getConnection()->fetchOne('SELECT email FROM admin WHERE id = ?', [$id]);
        } catch (\Throwable) {
            return null;
        }

        return is_string($email) ? $email : null;
    }

    public static function clientEmail(\Pimple\Container $di, int $id): ?string
    {
        try {
            $email = $di['em']->getConnection()->fetchOne('SELECT email FROM client WHERE id = ?', [$id]);
        } catch (\Throwable) {
            return null;
        }

        return is_string($email) ? $email : null;
    }

    /** The fields a row's hash covers, in a fixed order, and the row before it. */
    public static function hash(array $row): string
    {
        $fields = [];
        foreach (['created_at', 'area', 'event', 'actor_type', 'actor_id', 'actor', 'subject_type', 'subject_id', 'subject', 'ip', 'country', 'details'] as $field) {
            $value = $row[$field] ?? null;
            $fields[] = $value === null ? null : (string) $value;
        }

        return hash_hmac('sha256', (string) $row['prev_hash'] . "\n" . json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'clientlix-audit|' . (string) Config::getProperty('info.salt', ''));
    }

    private static function present(array $row): array
    {
        $details = is_string($row['details']) ? json_decode($row['details'], true) : null;

        return [
            'id' => (int) $row['id'],
            'created_at' => $row['created_at'],
            'area' => $row['area'],
            'event' => $row['event'],
            'event_name' => self::EVENTS[$row['event']] ?? $row['event'],
            'actor_type' => $row['actor_type'],
            'actor_id' => $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
            'actor' => $row['actor'],
            'subject_type' => $row['subject_type'],
            'subject_id' => $row['subject_id'] !== null ? (int) $row['subject_id'] : null,
            'subject' => $row['subject'],
            'ip' => $row['ip'],
            'country' => $row['country'],
            'details' => is_array($details) ? $details : [],
        ];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private static function where(array $filters): array
    {
        $clauses = [];
        $params = [];
        $event = (string) ($filters['event'] ?? '');
        if ($event !== '') {
            if (str_ends_with($event, '.')) {
                $clauses[] = 'event LIKE ?';
                $params[] = addcslashes($event, '%_\\') . '%';
            } else {
                $clauses[] = 'event = ?';
                $params[] = $event;
            }
        }
        if (in_array($filters['area'] ?? null, ['staff', 'client', 'system'], true)) {
            $clauses[] = 'area = ?';
            $params[] = $filters['area'];
        }
        foreach (['actor', 'subject'] as $who) {
            if (in_array($filters[$who . '_type'] ?? null, ['staff', 'client', 'user', 'guest', 'system'], true)) {
                $clauses[] = $who . '_type = ?';
                $params[] = $filters[$who . '_type'];
                if (isset($filters[$who . '_id']) && ctype_digit((string) $filters[$who . '_id'])) {
                    $clauses[] = $who . '_id = ?';
                    $params[] = (int) $filters[$who . '_id'];
                }
            }
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $clauses[] = '(actor LIKE ? OR subject LIKE ? OR ip LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $date = (string) ($filters[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $clauses[] = 'created_at ' . $op . ' ?';
                $params[] = $date . ($key === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }

        return [$clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses), $params];
    }

    private static function area(string $event, string $actorType): string
    {
        return match (true) {
            str_starts_with($event, 'client.') => 'client',
            str_starts_with($event, 'account.') => in_array($actorType, ['client', 'user'], true) ? 'client' : ($actorType === 'staff' ? 'staff' : 'system'),
            $actorType === 'system' => 'system',
            default => 'staff',
        };
    }

    private static function ip(\Pimple\Container $di): ?string
    {
        if (PHP_SAPI === 'cli') {
            return null;
        }
        try {
            return $di['request']->getClientIp();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function cut(mixed $text): ?string
    {
        return $text === null || $text === '' ? null : mb_substr((string) $text, 0, 191);
    }

    /** A cell a spreadsheet would read as a formula gets a leading quote (CSV injection). */
    private static function csvCell(mixed $value): string
    {
        $text = (string) $value;

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $text : $text;
    }

    /** Runs $work while holding the log's lock (MySQL), so two writers never chain to the same row. */
    private static function locked(\Doctrine\DBAL\Connection $db, callable $work): mixed
    {
        $mysql = $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
        if ($mysql && (int) $db->fetchOne('SELECT GET_LOCK(?, 5)', [self::LOCK]) !== 1) {
            throw new \RuntimeException('the audit log is busy');
        }
        try {
            return $work();
        } finally {
            if ($mysql) {
                $db->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK]);
            }
        }
    }
}
