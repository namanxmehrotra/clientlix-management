<?php

declare(strict_types=1);

namespace Clientlix;

/**
 * Clientlix (Phase 8, #254): how much of a person's IP address is saved (System → Settings → Clients → Privacy,
 * `ip_logging` of the client settings):
 *
 *   full    the whole address (the default, as before)
 *   masked  the network only: the last part of an IPv4 address and the last 80 bits of an IPv6 address are zeroed
 *           (203.0.113.57 → 203.0.113.0, 2001:db8:1:2:3::9 → 2001:db8:1::)
 *   off     no address at all
 *
 * It applies to what is saved about people: sign-ins, activity, API calls, sign-ups, password resets, ticket
 * messages, ratings and the audit log. The address in use is still seen while a request runs (rate limits, the
 * blocked-IP list, sign-in alerts look up the country first), and addresses of servers and payment gateways are
 * not people's and stay whole.
 */
final class IpLogging
{
    public const MODES = ['full', 'masked', 'off'];
    /** The tables whose `ip` column is a person's address (RedBean beans and Doctrine entities are masked on save). */
    public const PERSON_TABLES = [
        'activity_admin_history', 'activity_client_history', 'activity_system', 'admin_password_reset',
        'client', 'client_password_reset', 'support_ticket_message', 'client_user',
    ];

    /** The mode set by staff; tests set it. */
    public static ?string $mode = null;

    public static function mode(?\Pimple\Container $di): string
    {
        if (self::$mode !== null) {
            return self::$mode;
        }
        if ($di === null) {
            return 'full';
        }
        try {
            $mode = (string) (($di['mod_config']('client'))['ip_logging'] ?? 'full');
        } catch (\Throwable) {
            return 'full';
        }

        return in_array($mode, self::MODES, true) ? $mode : 'full';
    }

    /** The address to save, by the mode: whole, masked or null. Anything that is not an IP address is kept as is. */
    public static function store(?\Pimple\Container $di, mixed $ip): mixed
    {
        if (!is_string($ip) || $ip === '') {
            return $ip;
        }
        $mode = self::mode($di);
        if ($mode === 'full') {
            return $ip;
        }
        if ($mode === 'off') {
            return null;
        }

        return self::mask($ip);
    }

    /** The network of an address: IPv4 /24, IPv6 /48. A value that is not an address is returned unchanged. */
    public static function mask(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }
        if (strlen($packed) === 4) {
            return (string) inet_ntop(substr($packed, 0, 3) . "\0");
        }

        return (string) inet_ntop(substr($packed, 0, 6) . str_repeat("\0", 10));
    }
}
