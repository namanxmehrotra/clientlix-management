<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\Config;

/**
 * Session protection (Security → Settings → Sessions), checked on every web request with a session (core patch in
 * Clientlix\Session::setupSession()), on top of the same-browser check and the session lifespan:
 *
 * - Staff idle time-out (security.staff_idle_minutes, STAFF_IDLE by default): a staff session not used for that long is
 *   signed out. Clients (security.client_idle_minutes) only when set; 0 is off.
 * - Staff network lock (security.staff_network_lock, on by default): a staff session moving to another country or
 *   network (ASN; the /24 or /48 of the address where the network is not known) is signed out, whatever the browser
 *   looks like: a session cookie taken to another computer stops working there.
 *
 * Each ending goes in the audit log (staff.session_ended, client.session_ended) and the sign-in page says why.
 */
final class SessionGuard
{
    public const KEY = 'clientlix_guard';
    public const STAFF_IDLE = 30;
    public const MAX_IDLE = 1440;
    public const NOTICE = 'clientlix_session_notice';

    /** Tests set the clock. */
    public static ?\Closure $now = null;

    /** @return array{staff_idle: int, client_idle: int, network_lock: bool} */
    public static function settings(): array
    {
        $staff = Config::getProperty('security.staff_idle_minutes', self::STAFF_IDLE);
        $client = Config::getProperty('security.client_idle_minutes', 0);

        return [
            'staff_idle' => is_numeric($staff) ? max(0, min(self::MAX_IDLE, (int) $staff)) : self::STAFF_IDLE,
            'client_idle' => is_numeric($client) ? max(0, min(self::MAX_IDLE, (int) $client)) : 0,
            'network_lock' => (bool) Config::getProperty('security.staff_network_lock', true),
        ];
    }

    /** Checks the session of this request; ends the staff and/or client sign-in it holds when a rule says so. */
    public static function check(\Pimple\Container $di, string $ip): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        self::guard($di, $ip, $_SESSION);
    }

    /**
     * check() on a session's data ($session: $_SESSION, which $di['session'] also changes). An ending signs out
     * through $di['session'] and leaves the reason for the sign-in page.
     */
    public static function guard(\Pimple\Container $di, string $ip, array &$session): void
    {
        $now = self::$now !== null ? (self::$now)() : time();
        $settings = self::settings();
        $guard = is_array($session[self::KEY] ?? null) ? $session[self::KEY] : [];

        $admin = $session['admin'] ?? null;
        if (is_array($admin) && isset($admin['id'])) {
            $network = $settings['network_lock'] ? self::network($di, $ip) : '';
            $staff = is_array($guard['staff'] ?? null) && (int) ($guard['staff']['id'] ?? 0) === (int) $admin['id'] ? $guard['staff'] : ['id' => (int) $admin['id'], 'seen' => $now, 'net' => $network];
            $reason = match (true) {
                $settings['staff_idle'] > 0 && $now - (int) $staff['seen'] > $settings['staff_idle'] * 60 => 'idle',
                $settings['network_lock'] && $network !== '' && ($staff['net'] ?? '') !== '' && $staff['net'] !== $network => 'network',
                default => null,
            };
            if ($reason !== null) {
                unset($guard['staff']);
                $session[self::KEY] = $guard;
                self::end($di, 'staff', (int) $admin['id'], (string) ($admin['email'] ?? ''), $reason, $ip, (string) ($staff['net'] ?? ''), $network);
                $guard = is_array($session[self::KEY] ?? null) ? $session[self::KEY] : [];
            } else {
                $guard['staff'] = ['id' => (int) $admin['id'], 'seen' => $now, 'net' => ($staff['net'] ?? '') !== '' ? $staff['net'] : $network];
            }
        } else {
            unset($guard['staff']);
        }

        $client = $session['client_id'] ?? null;
        if (is_int($client)) {
            $seen = (int) ($guard['client']['id'] ?? 0) === $client ? (int) ($guard['client']['seen'] ?? $now) : $now;
            // Staff signed in as the client are not timed out on the client's rule.
            if ($settings['client_idle'] > 0 && !is_array($session['admin'] ?? null) && $now - $seen > $settings['client_idle'] * 60) {
                unset($guard['client']);
                $session[self::KEY] = $guard;
                self::end($di, 'client', $client, '', 'idle', $ip, '', '');
                $guard = is_array($session[self::KEY] ?? null) ? $session[self::KEY] : [];
            } else {
                $guard['client'] = ['id' => $client, 'seen' => $now];
            }
        } else {
            unset($guard['client']);
        }

        if ($guard === []) {
            unset($session[self::KEY]);
        } else {
            $session[self::KEY] = $guard;
        }
    }

    /** The sign-in page's note after an ending, once. */
    public static function takeNotice(\Pimple\Container $di, string $area): ?string
    {
        $notice = $di['session']->get(self::NOTICE);
        if (!is_array($notice) || ($notice['area'] ?? '') !== $area) {
            return null;
        }
        $di['session']->delete(self::NOTICE);

        return (string) $notice['reason'];
    }

    /** Security → Settings → Sessions: saves the time-outs and the network lock into config.php. */
    public static function save(array $data): array
    {
        $staff = filter_var($data['staff_idle'] ?? self::STAFF_IDLE, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_IDLE]]);
        $client = filter_var($data['client_idle'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_IDLE]]);
        if ($staff === false || $client === false) {
            throw new \Clientlix\InformationException('Enter 0 to :max minutes (0 is off).', [':max' => self::MAX_IDLE]);
        }
        if ($staff > 0 && $staff < 5) {
            throw new \Clientlix\InformationException('Give staff at least 5 minutes, or 0 to switch the time-out off.');
        }

        return ['staff_idle_minutes' => $staff, 'client_idle_minutes' => $client, 'staff_network_lock' => !empty($data['network_lock'])];
    }

    /**
     * "Sign out everyone": ends every staff session but this one ($who staff; the caller's other browsers too), or
     * every client session ($who clients). Returns how many.
     */
    public static function endAll(\Pimple\Container $di, string $who): int
    {
        $db = $di['em']->getConnection();
        $profile = $di['mod_service']('profile');
        $ended = 0;
        $current = session_id();
        foreach ($db->fetchAllAssociative("SELECT id, content FROM session WHERE content IS NOT NULL AND content <> ''") as $row) {
            if ($row['id'] === $current) {
                continue;
            }
            $login = $profile->sessionLogin((string) $row['content']);
            $match = $who === 'staff' ? $login['admin_id'] !== null : $login['client_id'] !== null && $login['admin_id'] === null;
            if ($match) {
                $ended += (int) $db->delete('session', ['id' => $row['id']]);
            }
        }
        AuditLog::write($di, 'sessions.ended', ['details' => ['who' => $who, 'sessions' => $ended]]);
        $di['logger']->setChannel('security')->info('Signed out %s %s sessions', $ended, $who);

        return $ended;
    }

    /** The place an address is in for the network lock: country and network, or its /24 (/48 for IPv6). */
    public static function network(\Pimple\Container $di, string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        $place = SignInHistory::locate($di, $ip);
        if ($place['asn'] !== null) {
            return $place['country'] . '|AS' . $place['asn'];
        }
        $packed = (string) inet_pton($ip);

        return 'net|' . bin2hex(substr($packed, 0, strlen($packed) === 4 ? 3 : 6));
    }

    private static function end(\Pimple\Container $di, string $area, int $id, string $email, string $reason, string $ip, string $from, string $to): void
    {
        $session = $di['session'];
        $session->destroy($area === 'staff' ? 'admin' : 'client');
        $session->set(self::NOTICE, ['area' => $area, 'reason' => $reason]);
        AuditLog::write($di, $area . '.session_ended', [
            'subject_type' => $area, 'subject_id' => $id, 'subject' => $email !== '' ? $email : ($area === 'staff' ? AuditLog::staffEmail($di, $id) : AuditLog::clientEmail($di, $id)),
            'actor' => ['type' => 'system', 'id' => null, 'name' => 'session protection'],
            'ip' => $ip,
            'details' => array_filter(['reason' => $reason, 'from' => $reason === 'network' ? $from : null, 'to' => $reason === 'network' ? $to : null]),
        ]);
        $di['logger']->setChannel('security')->info('Session protection signed out %s #%s (%s) from IP %s', $area, $id, $reason, $ip);
    }
}
