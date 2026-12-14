<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #65): TDS (Mod\Invoice\Tds): the amount on the value before GST rounded to the rupee, the PAN
 * from a GSTIN, and the TDS Register in the reports list.
 */

use Clientlix\Mod\Invoice\Reports;
use Clientlix\Mod\Invoice\Tds;

test('TDS is the rate on the value before GST, rounded to the rupee', function (): void {
    expect(Tds::amountFor(10000, 10))->toBe(1000.0)
        ->and(Tds::amountFor(12345.67, 2))->toBe(247.0)
        ->and(Tds::amountFor(999, 1))->toBe(10.0)
        ->and(Tds::SECTIONS['194J_prof'][1])->toBe(10.0)
        ->and(Tds::SECTIONS['194J_tech'][1])->toBe(2.0);
});

test('the PAN comes from a valid GSTIN and is checked for its shape', function (): void {
    // A GSTIN with the right check character: 27 (Maharashtra) + PAN AAPFU0939F + 1 + Z + check.
    $gstin = '27AAPFU0939F1Z' . Clientlix\Mod\Invoice\Gst::checkChar('27AAPFU0939F1Z');

    expect(Tds::panFromGstin($gstin))->toBe('AAPFU0939F')
        ->and(Tds::panFromGstin('27AAPFU0939F1ZX'))->toBeNull()
        ->and(Tds::validPan('AAPFU0939F'))->toBeTrue()
        ->and(Tds::validPan('AAPF0939F'))->toBeFalse();
});

test('the section list names each rate, and the TDS Register is a billing report', function (): void {
    expect(Tds::options()['194J_prof'])->toBe('194J professional fees (10%)')
        ->and(Tds::options()['194Q'])->toBe('194Q purchase of goods (0.1%)')
        ->and(Tds::options()['other'])->toBe('Other')
        ->and(Reports::REPORTS['tds_register'])->toBe('billing');
});
