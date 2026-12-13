<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 8, #1704): restoring a database backup and rolling an update back from the admin panel.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Clientlix\Restore;

function restoreFolder(array $updates): string
{
    $folder = sys_get_temp_dir() . '/clx-restore-' . bin2hex(random_bytes(4));
    mkdir($folder, 0o700, true);
    foreach ($updates as $name => $complete) {
        mkdir($folder . '/' . $name);
        if ($complete) {
            foreach (['database.sql.gz', 'files.zip', 'added.json'] as $file) {
                file_put_contents($folder . '/' . $name . '/' . $file, $file === 'added.json' ? '[]' : 'x');
            }
        }
    }

    return $folder;
}

test('the last update is the newest update backup folder, and it can be rolled back only while its version runs', function (): void {
    $folder = restoreFolder([
        'update-1.0.0-to-1.1.0-20261201-101500' => true,
        'update-1.1.0-to-1.2.0-20261210-090000' => true,
        'update-junk' => true,
    ]);
    mkdir($folder . '/db_backup_x');

    $last = Restore::lastUpdate('1.2.0', $folder);
    expect($last['name'])->toBe('update-1.1.0-to-1.2.0-20261210-090000')
        ->and($last['from'])->toBe('1.1.0')
        ->and($last['to'])->toBe('1.2.0')
        ->and($last['made_at'])->toBe('2026-12-10 09:00:00')
        ->and($last['can_roll_back'])->toBeTrue()
        ->and(Restore::lastUpdate('1.3.0', $folder)['can_roll_back'])->toBeFalse();
});

test('an incomplete update backup cannot be rolled back, and no backup is null', function (): void {
    expect(Restore::lastUpdate('1.2.0', restoreFolder(['update-1.1.0-to-1.2.0-20261210-090000' => false]))['can_roll_back'])->toBeFalse()
        ->and(Restore::lastUpdate('1.2.0', restoreFolder([])))->toBeNull();
});

test('a restore or roll back needs its confirmation word, and nothing is touched without it', function (): void {
    $di = new Pimple\Container();
    expect(fn () => Restore::database($di, 'db_backup.sql.gz', null, 'yes'))->toThrow(InformationException::class, 'Type RESTORE to confirm.')
        ->and(fn () => Restore::rollback($di, 'RESTORE', restoreFolder([])))->toThrow(InformationException::class, 'Type ROLL BACK to confirm.');
});

test('a roll back with no update to undo, or a backup name that is not kept here, is refused', function (): void {
    $di = new Pimple\Container();
    $folder = restoreFolder(['update-1.0.0-to-0.9.0-20261210-090000' => true]);
    expect(fn () => Restore::rollback($di, 'roll back', $folder))->toThrow(InformationException::class, 'There is no update to roll back')
        ->and(fn () => Restore::database($di, '../../etc/passwd', null, 'restore'))->toThrow(InformationException::class, 'That backup is not on this server.')
        ->and(fn () => Restore::database($di, null, null, 'restore'))->toThrow(InformationException::class, 'Choose a backup to restore.');
});

test('a file that is not a whole Clientlix dump is refused before anything changes', function (): void {
    $file = sys_get_temp_dir() . '/clx-restore-' . bin2hex(random_bytes(4)) . '.sql.gz';
    file_put_contents($file, gzencode("CREATE TABLE x (id int);\n"));
    expect(fn () => Restore::database(new Pimple\Container(), null, $file, 'RESTORE'))
        ->toThrow(InformationException::class, 'This is not a complete Clientlix database backup');
});
