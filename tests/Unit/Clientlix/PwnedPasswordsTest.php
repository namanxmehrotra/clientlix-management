<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #69): the breached-password check (Clientlix\PwnedPasswords), with a fake range answer: only
 * the 5-character hash prefix is asked for, the rest is matched here.
 */

use Clientlix\InformationException;
use Clientlix\PwnedPasswords;

afterEach(function (): void {
    PwnedPasswords::$fetch = null;
});

test('a password in the range answer counts, others do not, and only the hash prefix is asked for', function (): void {
    $asked = [];
    $hash = strtoupper(sha1('Password123'));
    PwnedPasswords::$fetch = function (string $prefix) use (&$asked, $hash): string {
        $asked[] = $prefix;

        return "0018A45C4D1DEF81644B54AB7F969B88D65:1\r\n" . substr($hash, 5) . ":45021\r\nFFFFF00000000000000000000000000000A:0";
    };
    $di = new Pimple\Container();

    expect(PwnedPasswords::count($di, 'Password123'))->toBe(45021)
        ->and(PwnedPasswords::count($di, 'Vx7!quiet-orchid-lantern'))->toBe(0)
        ->and($asked[0])->toBe(substr($hash, 0, 5))
        ->and(strlen($asked[0]))->toBe(5);
});

test('the check refuses a breached password and fails open without an answer', function (): void {
    $di = new Pimple\Container();
    $hash = strtoupper(sha1('Password123'));
    PwnedPasswords::$fetch = fn (string $prefix): string => substr($hash, 5) . ':3';

    expect(fn () => PwnedPasswords::check($di, 'Password123'))->toThrow(InformationException::class, 'appeared in a data breach');

    PwnedPasswords::$fetch = fn (string $prefix): ?string => null;
    PwnedPasswords::check($di, 'Password123');
    expect(true)->toBeTrue();
});

test('the password rules call the check', function (): void {
    $di = new Pimple\Container();
    $validator = new Clientlix\Validate();
    $validator->setDi($di);
    PwnedPasswords::$fetch = fn (string $prefix): string => substr(strtoupper(sha1('Password123')), 5) . ':3';

    expect(fn () => $validator->isPasswordStrong('Password123'))->toThrow(InformationException::class, 'appeared in a data breach')
        ->and($validator->isPasswordStrong('Kq7-ochre-Lantern-19'))->toBeTrue();
});
