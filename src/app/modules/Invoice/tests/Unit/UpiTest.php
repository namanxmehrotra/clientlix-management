<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #64): UPI on invoices (Mod\Invoice\Upi) and the QR encoder behind it (Clientlix\QrCode).
 * The encoder was checked against a QR reader for versions 1 to 10; these tests pin its shape.
 */

use Clientlix\Mod\Invoice\Upi;
use Clientlix\QrCode;

test('a UPI ID is a handle, @ and the bank or app', function (): void {
    expect(Upi::validVpa('medialix@okhdfcbank'))->toBeTrue()
        ->and(Upi::validVpa('naman.m-1@ybl'))->toBeTrue()
        ->and(Upi::validVpa('medialix'))->toBeFalse()
        ->and(Upi::validVpa('a@b'))->toBeFalse()
        ->and(Upi::validVpa('x y@upi'))->toBeFalse();
});

test('the UPI link carries the payee, the rupee amount and the invoice', function (): void {
    expect(Upi::link('medialix@okicici', 'Medialix Communications LLP', 11800, 'Invoice CLX00042'))
        ->toBe('upi://pay?pa=medialix@okicici&pn=Medialix%20Communications%20LLP&am=11800.00&cu=INR&tn=Invoice%20CLX00042');
});

test('the QR code grows with the text and has its three finder patterns', function (): void {
    $small = QrCode::matrix('hi');
    $upi = QrCode::matrix(Upi::link('medialix@okicici', 'Medialix Communications LLP', 11800, 'Invoice CLX00042'));

    expect(count($small))->toBe(21)
        ->and(count($upi))->toBeGreaterThan(21)
        ->and(count($upi[0]))->toBe(count($upi));
    foreach ([[0, 0], [count($upi) - 7, 0], [0, count($upi) - 7]] as [$x, $y]) {
        expect($upi[$y][$x])->toBeTrue()->and($upi[$y + 1][$x + 1])->toBeFalse()->and($upi[$y + 3][$x + 3])->toBeTrue();
    }
    expect(QrCode::svg('hi'))->toStartWith('<svg ')->toContain('<path fill="#000000"');
});

test('text too long for the encoder is refused', function (): void {
    QrCode::matrix(str_repeat('x', 300));
})->throws(InvalidArgumentException::class);
