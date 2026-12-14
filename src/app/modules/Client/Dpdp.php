<?php

declare(strict_types=1);

namespace Clientlix\Mod\Client;

/**
 * Clientlix (Phase 10, #66): India's Digital Personal Data Protection Act, 2023.
 *
 * - Consent: each sign-up keeps a record of the notice the client agreed to (the terms and privacy policy addresses),
 *   when and from where (the IP address as the IP Addresses setting saves it). Marketing email consent is the
 *   existing opt-out (Privacy.php); both are in the client's data download.
 * - Grievance officer: the name, email and phone set in Clients settings, Privacy, shown on the client's Privacy tab
 *   (section 8(10): a way to raise a complaint).
 * - Data requests: the client's data download and account deletion request (Privacy.php) when the privacy tools are on.
 */
final class Dpdp
{
    public const TABLE = 'mod_clientlix_consent';

    /** @return array{name: string, email: string, phone: string}|null the grievance officer, or null when not set */
    public static function grievance(\Pimple\Container $di): ?array
    {
        try {
            $config = $di['mod_config']('client');
        } catch (\Throwable) {
            return null;
        }
        $officer = [
            'name' => trim((string) ($config['dpdp_grievance_name'] ?? '')),
            'email' => trim((string) ($config['dpdp_grievance_email'] ?? '')),
            'phone' => trim((string) ($config['dpdp_grievance_phone'] ?? '')),
        ];

        return $officer['name'] !== '' && ($officer['email'] !== '' || $officer['phone'] !== '') ? $officer : null;
    }

    /** Keeps a consent the client gave (or withdrew) for a purpose, with the notice it was given on. Never fails the caller. */
    public static function record(\Pimple\Container $di, int $clientId, string $purpose, string $notice, bool $given = true, mixed $ip = null): void
    {
        try {
            $db = $di['em']->getConnection();
            $db->insert(self::TABLE, [
                'client_id' => $clientId,
                'purpose' => substr($purpose, 0, 32),
                'notice' => mb_substr($notice, 0, 255),
                'given' => $given ? 1 : 0,
                'ip' => \Clientlix\IpLogging::store($di, $ip),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            error_log('DPDP consent was not recorded: ' . $e->getMessage());
        }
    }

    /** The sign-up consent: the terms and privacy policy the client agreed to. */
    public static function signup(\Pimple\Container $di, int $clientId, mixed $ip): void
    {
        try {
            $company = $di['mod_service']('system')->getCompany();
        } catch (\Throwable) {
            $company = [];
        }
        $links = array_filter([(string) ($company['terms_url'] ?? '') ?: '/tos', (string) ($company['privacy_url'] ?? '') ?: '/privacy-policy']);
        self::record($di, $clientId, 'account', 'Terms and privacy policy: ' . implode(' ', $links), true, $ip);
    }

    /** @return list<array{purpose: string, notice: ?string, given: bool, created_at: string}> the client's consents, newest first */
    public static function consents(\Pimple\Container $di, int $clientId): array
    {
        try {
            $rows = $di['em']->getConnection()->fetchAllAssociative('SELECT purpose, notice, given, ip, created_at FROM ' . self::TABLE . ' WHERE client_id = ? ORDER BY id DESC', [$clientId]);
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $r): array => ['purpose' => (string) $r['purpose'], 'notice' => $r['notice'], 'given' => (bool) $r['given'], 'ip' => $r['ip'], 'created_at' => (string) $r['created_at']], $rows);
    }
}
