<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\InformationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * API key limits (Phase 10, #70): each staff member can limit their own API key (Staff → Profile → API) to chosen IP
 * addresses or networks (CIDR) and give it an expiry date. The API's key sign-in (Api Controller core patch) refuses
 * the key from another address or after the date. The rules sit in mod_clientlix_state (STATE) by staff id; the
 * site-wide "allowed IPs" of the API settings still apply on top.
 *
 * A call signed in with a key is marked in its session (API_CALL), so the browser-only checks (StaffMfa, StepUp) leave it alone.
 */
final class ApiKeyRules
{
    public const string STATE = 'api_key_rules';
    public const string API_CALL = 'clientlix_api_key_call';
    public const int MAX_IPS = 50;

    /** @return array{ips: list<string>, expires: ?string} */
    public static function get(\Pimple\Container $di, int $adminId): array
    {
        $rule = self::all($di)[(string) $adminId] ?? [];

        return [
            'ips' => array_values(array_filter((array) ($rule['ips'] ?? []), is_string(...))),
            'expires' => is_string($rule['expires'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rule['expires']) === 1 ? $rule['expires'] : null,
        ];
    }

    /**
     * Saves `ips` (list or text, one address or CIDR network per line or comma) and `expires` (YYYY-MM-DD, empty for
     * none).
     *
     * @return array{ips: list<string>, expires: ?string}
     */
    public static function save(\Pimple\Container $di, int $adminId, array $data): array
    {
        $ips = $data['ips'] ?? [];
        $ips = is_array($ips) ? $ips : preg_split('/[\s,]+/', (string) $ips);
        $ips = array_values(array_unique(array_filter(array_map(static fn ($ip): string => trim((string) $ip), $ips), static fn (string $ip): bool => $ip !== '')));
        if (count($ips) > self::MAX_IPS) {
            throw new InformationException('At most :max addresses.', [':max' => self::MAX_IPS]);
        }
        foreach ($ips as $ip) {
            if (!self::validAddress($ip)) {
                throw new InformationException('Not an IP address or network: :ip', [':ip' => $ip]);
            }
        }
        $expires = trim((string) ($data['expires'] ?? ''));
        if ($expires !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $expires);
            if ($date === false || $date->format('Y-m-d') !== $expires) {
                throw new InformationException('Enter the expiry date as YYYY-MM-DD.');
            }
            if ($expires < date('Y-m-d')) {
                throw new InformationException('Choose an expiry date from today on.');
            }
        }
        $all = self::all($di);
        $all[(string) $adminId] = ['ips' => $ips, 'expires' => $expires === '' ? null : $expires];
        if ($ips === [] && $expires === '') {
            unset($all[(string) $adminId]);
        }
        self::store($di, $all);
        AuditLog::write($di, 'staff.api_key', ['details' => ['ips' => $ips === [] ? 'any' : implode(', ', $ips), 'expires' => $expires === '' ? 'never' : $expires]]);

        return self::get($di, $adminId);
    }

    /** The key sign-in (Api Controller core patch): refuses the key from another address or after its date. */
    public static function check(\Pimple\Container $di, int $adminId, string $ip): void
    {
        $rule = self::get($di, $adminId);
        if ($rule['expires'] !== null && date('Y-m-d') > $rule['expires']) {
            throw new InformationException('Authentication Failed: this API key has expired.', null, 207);
        }
        if ($rule['ips'] !== [] && !IpUtils::checkIp($ip, $rule['ips'])) {
            throw new InformationException('Authentication Failed: this API key may not be used from :ip.', [':ip' => $ip], 208);
        }
    }

    /** Whether this request signed in with an API key (not a browser session). */
    public static function isKeyCall(\Pimple\Container $di): bool
    {
        return $di['session']->get(self::API_CALL) !== null;
    }

    public static function validAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (preg_match('#^(.+)/(\d{1,3})$#', $ip, $m) !== 1 || filter_var($m[1], FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return (int) $m[2] <= (str_contains($m[1], ':') ? 128 : 32);
    }

    /** @return array<string, array> */
    private static function all(\Pimple\Container $di): array
    {
        try {
            $json = $di['em']->getConnection()->fetchOne('SELECT value FROM mod_clientlix_state WHERE name = ?', [self::STATE]);
        } catch (\Throwable) {
            return [];
        }
        $value = is_string($json) ? json_decode($json, true) : null;

        return is_array($value) ? $value : [];
    }

    private static function store(\Pimple\Container $di, array $value): void
    {
        $db = $di['em']->getConnection();
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $now = date('Y-m-d H:i:s');
        if ($db->executeStatement('UPDATE mod_clientlix_state SET value = ?, updated_at = ? WHERE name = ?', [$json, $now, self::STATE]) === 0
            && $db->fetchOne('SELECT 1 FROM mod_clientlix_state WHERE name = ?', [self::STATE]) === false) {
            $db->insert('mod_clientlix_state', ['name' => self::STATE, 'value' => $json, 'updated_at' => $now]);
        }
    }
}
