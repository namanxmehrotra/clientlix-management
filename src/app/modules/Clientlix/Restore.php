<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\InformationException;

/**
 * Clientlix (Phase 8, #1704): restores from the admin panel (Super Administrators, Backups page).
 *
 * - database(): loads a database backup back: one kept on this server (Backups::localFiles()) or an uploaded
 *   .sql.gz made by Clientlix (DatabaseDump::write()). The database as it is now is backed up first and kept on
 *   this server, so a restore can itself be undone.
 * - rollback(): puts back the version that ran before the last update, from the backup the update made
 *   (UpdateBackup: the database dump, the files it replaced and the list of files it added). Only while that
 *   update is the version running.
 *
 * Both replace the whole database: everything saved since the backup (orders, payments, tickets) is lost, so
 * staff type a confirmation word. While they run the site is closed like during an update (the .update-lock file
 * app/load.php checks), so no request saves anything half-way.
 */
final class Restore
{
    public const CONFIRM = 'RESTORE';
    public const ROLLBACK_CONFIRM = 'ROLL BACK';
    /** The kept safety backup is not pruned by the daily backup's retention for this long. */
    private const KEEP_DAYS = 3650;

    /**
     * Restores a kept backup by name ($name) or an uploaded file ($upload, a path). Answers the name of the safety
     * backup of the database as it was.
     *
     * @return array{restored: string, safety_backup: string}
     */
    public static function database(\Pimple\Container $di, ?string $name, ?string $upload, string $confirm): array
    {
        self::confirmed($confirm, self::CONFIRM);
        if ($name !== null && $name !== '') {
            $file = Backups::localPath($name);
            if ($file === null) {
                throw new InformationException('That backup is not on this server.');
            }
            $label = $name;
        } elseif ($upload !== null && is_file($upload)) {
            $file = $upload;
            $label = 'uploaded file';
        } else {
            throw new InformationException('Choose a backup to restore.');
        }
        if (!DatabaseDump::complete($file)) {
            throw new InformationException('This is not a complete Clientlix database backup (.sql.gz): nothing was changed.');
        }

        $safety = self::safetyBackup($di);
        self::closed(static function () use ($di, $file): void {
            DatabaseDump::restore($di['em']->getConnection(), $file);
        });
        $di['logger']->setChannel('backup')->info(sprintf('Database restored from %s; the database before it is kept as %s', $label, $safety));
        AuditLog::write($di, 'system.restored', ['details' => ['backup' => $label, 'safety_backup' => $safety]]);

        return ['restored' => $label, 'safety_backup' => $safety];
    }

    /**
     * The backup of the last update, or null: its folder name, the versions, when it was made, and whether it can
     * be rolled back now (the update it was made for is the version running).
     *
     * @return array{name: string, from: string, to: string, made_at: string, dir: string, can_roll_back: bool}|null
     */
    public static function lastUpdate(?string $current = null, ?string $folder = null): ?array
    {
        $current ??= \Clientlix\Version::CLIENTLIX;
        try {
            $folder ??= Backups::localDir();
        } catch (\Throwable) {
            return null;
        }
        $last = null;
        foreach (glob($folder . '/update-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_link($dir) || preg_match('/\Aupdate-([A-Za-z0-9._-]+)-to-([A-Za-z0-9._-]+)-(\d{8})-(\d{6})\z/', basename($dir), $m) !== 1) {
                continue;
            }
            if ($last === null || strcmp($m[3] . $m[4], $last['stamp']) > 0) {
                $last = ['stamp' => $m[3] . $m[4], 'name' => basename($dir), 'from' => $m[1], 'to' => $m[2], 'dir' => $dir,
                    'made_at' => \DateTime::createFromFormat('YmdHis', $m[3] . $m[4])?->format('Y-m-d H:i:s') ?? ''];
            }
        }
        if ($last === null) {
            return null;
        }
        $complete = is_file($last['dir'] . '/database.sql.gz') && is_file($last['dir'] . '/files.zip') && is_file($last['dir'] . '/added.json');
        unset($last['stamp']);
        $last['can_roll_back'] = $complete && $last['to'] === preg_replace('/[^A-Za-z0-9._-]/', '_', $current);

        return $last;
    }

    /**
     * Rolls the last update back: the database and the files as they were before it. The staff member is signed
     * out (the database is the old one).
     *
     * @return array{from: string, to: string, safety_backup: string}
     */
    public static function rollback(\Pimple\Container $di, string $confirm, ?string $folder = null, string $root = PATH_ROOT): array
    {
        self::confirmed($confirm, self::ROLLBACK_CONFIRM);
        $last = self::lastUpdate(null, $folder);
        if ($last === null || !$last['can_roll_back']) {
            throw new InformationException('There is no update to roll back: the backup of the update to the version running now is missing.');
        }
        $added = json_decode((string) file_get_contents($last['dir'] . '/added.json'), true);
        $backup = [
            'dir' => $last['dir'],
            'database' => $last['dir'] . '/database.sql.gz',
            'files' => $last['dir'] . '/files.zip',
            'replaced' => 0,
            'added' => is_array($added) ? array_values(array_filter($added, 'is_string')) : [],
        ];
        if (!DatabaseDump::complete($backup['database'])) {
            throw new InformationException('The database backup of the last update is incomplete: nothing was changed.');
        }

        $safety = self::safetyBackup($di);
        self::closed(static function () use ($di, $backup, $root, $last): void {
            DatabaseDump::restore($di['em']->getConnection(), $backup['database']);
            UpdateBackup::restoreFiles($backup, $root);
            self::markComplete($root, $last['from']);
        }, $root);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        $di['logger']->setChannel('update')->info(sprintf('Update rolled back from %s to %s; the database before it is kept as %s', $last['to'], $last['from'], $safety));
        AuditLog::write($di, 'system.rolled_back', ['details' => ['from' => $last['to'], 'to' => $last['from'], 'safety_backup' => $safety]]);

        return ['from' => $last['to'], 'to' => $last['from'], 'safety_backup' => $safety];
    }

    private static function confirmed(string $typed, string $word): void
    {
        if (strtoupper(trim($typed)) !== $word) {
            throw new InformationException('Type :word to confirm.', [':word' => $word]);
        }
    }

    /** Backs up the database as it is now, kept on this server; answers its file name. */
    private static function safetyBackup(\Pimple\Container $di): string
    {
        Backups::raiseMemoryLimit();
        [$tmp, $name] = Backups::make($di);
        try {
            Backups::keep($tmp, $name, self::KEEP_DAYS);
        } finally {
            @unlink($tmp);
        }

        return $name;
    }

    /** Runs $work with the site closed (the update lock app/load.php honours) and no time limit. */
    private static function closed(\Closure $work, string $root = PATH_ROOT): void
    {
        $lock = $root . '/' . \Clientlix\Update::LOCK_FILENAME;
        if (is_file($lock) && time() - (int) @filemtime($lock) <= 600) {
            throw new InformationException('An update or restore is running. Wait for it to finish and try again.');
        }
        @unlink($lock);
        $handle = @fopen($lock, 'x');
        if ($handle === false) {
            throw new InformationException('An update or restore is running. Wait for it to finish and try again.');
        }
        fclose($handle);
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        try {
            $work();
        } finally {
            @unlink($lock);
        }
    }

    /**
     * The update finalization state of the version put back (UpdateFinalization reads it on the next request), so
     * the site opens on the old version without asking to finalize the update that was rolled back.
     */
    private static function markComplete(string $root, string $version): void
    {
        $base = \Clientlix\Version::VERSION;
        $source = @file_get_contents($root . '/app/core/Clientlix/Version.php');
        if (is_string($source) && preg_match("/const string VERSION = '([^']+)'/", $source, $m) === 1) {
            $base = $m[1];
        }
        $now = date(DATE_ATOM);
        $dir = defined('PATH_DATA') ? PATH_DATA : $root . '/storage';
        @file_put_contents($dir . '/' . \Clientlix\UpdateFinalization::STATE_FILENAME, json_encode([
            'status' => 'complete',
            'version' => $base,
            'clientlix' => $version,
            'from_version' => null,
            'target_version' => $base,
            'finalized_at' => $now,
            'completed_at' => $now,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
