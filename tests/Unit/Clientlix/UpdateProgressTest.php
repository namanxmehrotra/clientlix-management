<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 8, #65): the live steps of System → Update.
 */

use Clientlix\UpdateProgress;

function updateProgressRoot(): string
{
    $root = sys_get_temp_dir() . '/clx-progress-' . bin2hex(random_bytes(4));
    mkdir($root . '/storage', 0o700, true);

    return $root;
}

test('each step records the ones before it as done, and finish marks all done', function (): void {
    $root = updateProgressRoot();
    $token = str_repeat('ab', 16);

    expect(UpdateProgress::read($token, $root))->toBeNull();

    UpdateProgress::write($token, 'backup', 'running', $root);
    $progress = json_decode((string) UpdateProgress::read($token, $root), true);
    expect($progress['step'])->toBe('backup')
        ->and($progress['state'])->toBe('running')
        ->and($progress['done'])->toBe(['check', 'download', 'verify']);

    UpdateProgress::write($token, 'migrate', 'failed', $root);
    expect(json_decode((string) UpdateProgress::read($token, $root), true)['state'])->toBe('failed');

    UpdateProgress::write($token, 'finish', 'done', $root);
    expect(json_decode((string) UpdateProgress::read($token, $root), true)['done'])->toBe(UpdateProgress::STEPS);
});

test('a token, step or state that is not ours writes and reads nothing', function (): void {
    $root = updateProgressRoot();
    UpdateProgress::write('../../etc/passwd', 'check', 'running', $root);
    UpdateProgress::write(null, 'check', 'running', $root);
    UpdateProgress::write(str_repeat('cd', 16), 'reboot', 'running', $root);
    UpdateProgress::write(str_repeat('cd', 16), 'check', 'exploded', $root);

    expect(glob(UpdateProgress::dir($root) . '/*') ?: [])->toBe([])
        ->and(UpdateProgress::read('../../etc/passwd', $root))->toBeNull()
        ->and(UpdateProgress::read(str_repeat('CD', 16), $root))->toBeNull();
});

test('a new update removes progress files over an hour old', function (): void {
    $root = updateProgressRoot();
    $old = str_repeat('01', 16);
    UpdateProgress::write($old, 'finish', 'done', $root, time() - 7200);
    touch(UpdateProgress::dir($root) . '/' . $old . '.json', time() - 7200);

    UpdateProgress::write(str_repeat('02', 16), 'check', 'running', $root);

    expect(UpdateProgress::read($old, $root))->toBeNull()
        ->and(UpdateProgress::read(str_repeat('02', 16), $root))->not->toBeNull();
});

test('the token is tied to the session and the install', function (): void {
    $session = Mockery::mock();
    $session->allows('get')->with('csrf_token')->andReturn('csrf-one');
    $di = new Pimple\Container();
    $di['session'] = $session;

    $token = UpdateProgress::token($di);
    if (Clientlix\Config::getProperty('info.salt', '') === '') {
        expect($token)->toBeNull();

        return;
    }
    expect($token)->toMatch(UpdateProgress::TOKEN_PATTERN);

    $other = Mockery::mock();
    $other->allows('get')->with('csrf_token')->andReturn('csrf-two');
    $di2 = new Pimple\Container();
    $di2['session'] = $other;
    expect(UpdateProgress::token($di2))->not->toBe($token);
});
