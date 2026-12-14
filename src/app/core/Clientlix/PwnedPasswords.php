<?php

declare(strict_types=1);

namespace Clientlix;

/**
 * Breached-password check (Phase 10, #69): a new or changed password that appears in known data breaches is refused
 * (Validate::isPasswordStrong(), so every place that sets a password: sign-up, password change and reset, staff,
 * the installer).
 *
 * Privacy: k-anonymity. Only the first 5 characters of the password's SHA-1 hash go to the Pwned Passwords range API
 * (api.pwnedpasswords.com, by Have I Been Pwned); the matching is done here, so neither the password nor its full
 * hash leaves the server. Padding hides the size of the answer.
 *
 * Fails open: without an answer within TIMEOUT seconds (no network, the service down) the password is accepted, so a
 * sign-up never breaks on an outside service. Switched by Security → Settings → Sign-in ("breached", on unless saved off).
 */
final class PwnedPasswords
{
    public const string RANGE_URL = 'https://api.pwnedpasswords.com/range/';
    public const float TIMEOUT = 3.0;

    /** @var (callable(string): ?string)|null test seam: the range answer for a 5-character prefix */
    public static $fetch = null;

    /** How often the password appears in known breaches; 0 when not found or not checked. */
    public static function count(\Pimple\Container $di, string $password): int
    {
        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);
        $body = self::range($di, $prefix);
        if ($body === null) {
            return 0;
        }
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $parts = explode(':', trim($line), 2);
            if (count($parts) === 2 && hash_equals($suffix, strtoupper($parts[0]))) {
                return (int) $parts[1];
            }
        }

        return 0;
    }

    /** Refuses a password found in breaches while the check is on (the sign-in security setting). */
    public static function check(\Pimple\Container $di, string $password): void
    {
        if (!self::enabled($di)) {
            return;
        }
        if (self::count($di, $password) > 0) {
            throw new InformationException('This password has appeared in a data breach, so it is easy to guess. Please choose a different one.');
        }
    }

    public static function enabled(\Pimple\Container $di): bool
    {
        try {
            return (bool) (\Clientlix\Mod\Clientlix\SignInSecurity::settings($di)['breached'] ?? true);
        } catch (\Throwable) {
            // No database yet (the installer): on.
            return true;
        }
    }

    private static function range(\Pimple\Container $di, string $prefix): ?string
    {
        if (self::$fetch !== null) {
            return (self::$fetch)($prefix);
        }
        // Tests never reach the network.
        if (Environment::isTesting() || !isset($di['http_client'])) {
            return null;
        }
        try {
            $response = $di['http_client']->request('GET', self::RANGE_URL . $prefix, [
                'timeout' => self::TIMEOUT,
                'max_duration' => self::TIMEOUT,
                'headers' => ['Add-Padding' => 'true', 'User-Agent' => 'Clientlix'],
            ]);

            return $response->getStatusCode() === 200 ? $response->getContent() : null;
        } catch (\Throwable $e) {
            if (isset($di['logger'])) {
                $di['logger']->info('Breached-password check skipped: %s', $e->getMessage());
            }

            return null;
        }
    }
}
