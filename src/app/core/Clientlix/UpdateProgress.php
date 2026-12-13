<?php

declare(strict_types=1);

namespace Clientlix;

/**
 * Clientlix (Phase 8, #65): the live progress of System → Update. Update::performUpdate() writes each step as it
 * starts (check, download, verify, backup, unpack, migrate, finish), and whether it failed, to a small JSON file in
 * storage/update-progress/<token>.json. The update page reads it every second while the update request runs.
 *
 * The file is served by app/load.php (serveUpdateProgress()) before anything else loads, because the site refuses
 * every other request while files are unpacked. The token is an HMAC of the staff member's CSRF token with the
 * install's salt: only the browser that started the update knows it, and the file holds the step names only.
 */
final class UpdateProgress
{
    public const STEPS = ['check', 'download', 'verify', 'backup', 'unpack', 'migrate', 'finish'];
    public const TOKEN_PATTERN = '/\A[a-f0-9]{32}\z/';
    /** Files older than this are someone's finished update and are removed when a new one starts. */
    private const KEEP_SECONDS = 3600;

    /** The token of the signed-in staff member's session, or null without a session or salt. */
    public static function token(\Pimple\Container $di): ?string
    {
        try {
            $csrf = (string) $di['session']->get('csrf_token');
        } catch (\Throwable) {
            return null;
        }
        $salt = (string) Config::getProperty('info.salt', '');
        if ($csrf === '' || $salt === '') {
            return null;
        }

        return substr(hash_hmac('sha256', 'update-progress|' . $csrf, $salt), 0, 32);
    }

    public static function dir(?string $root = null): string
    {
        return ($root ?? PATH_ROOT) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'update-progress';
    }

    /**
     * Records that $step started ($state running), or that the update finished (step finish, state done) or failed
     * (state failed, at the step it was on). A token that is not one of ours writes nothing; a write that fails is
     * ignored: progress never stops an update.
     */
    public static function write(?string $token, string $step, string $state = 'running', ?string $root = null, ?int $now = null): void
    {
        if ($token === null || preg_match(self::TOKEN_PATTERN, $token) !== 1 || !in_array($step, self::STEPS, true) || !in_array($state, ['running', 'done', 'failed'], true)) {
            return;
        }
        $dir = self::dir($root);
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            return;
        }
        $now ??= time();
        if ($step === 'check') {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $old) {
                if ($now - (int) @filemtime($old) > self::KEEP_SECONDS) {
                    @unlink($old);
                }
            }
        }
        $index = array_search($step, self::STEPS, true);
        $done = $state === 'done' ? self::STEPS : array_slice(self::STEPS, 0, (int) $index);
        $json = json_encode(['step' => $step, 'state' => $state, 'done' => $done, 'steps' => self::STEPS, 'at' => $now], JSON_THROW_ON_ERROR);
        $file = $dir . DIRECTORY_SEPARATOR . $token . '.json';
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $file);
        }
    }

    /** What the update page reads: the JSON of a token, or null when there is none (yet). */
    public static function read(string $token, ?string $root = null): ?string
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        $json = @file_get_contents(self::dir($root) . DIRECTORY_SEPARATOR . $token . '.json');

        return is_string($json) && $json !== '' ? $json : null;
    }
}
