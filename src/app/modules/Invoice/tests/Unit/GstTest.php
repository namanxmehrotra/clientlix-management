<?php

declare(strict_types=1);

use Clientlix\InformationException;
use Clientlix\Mod\Invoice\Gst;

use function Tests\Helpers\container;

/** A container whose mod_invoice config holds the GST settings in $config. */
function gstDi(array $config = []): Pimple\Container
{
    $di = container();
    $config += ['gst_enabled' => '1', 'gst_state' => '19'];
    $extension = Mockery::mock();
    $extension->shouldReceive('getConfig')->with('mod_invoice')->andReturn($config);
    $di['mod_service'] = $di->protect(fn () => $extension);
    Gst::forget($di);

    return $di;
}

function gstClient(string $country, string $state = '', ?string $gstin = null): Model_Client
{
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->country = $country;
    $client->state = $state;
    $client->company_vat = $gstin;

    return $client;
}

// A published GSTIN (Domain India, Tamil Nadu) and one made for West Bengal with the check character.
const GST_TN = '33AAFCD9427N1Z9';

function gstWb(): string
{
    return '19ABCDE1234F1Z' . Gst::checkChar('19ABCDE1234F1Z');
}

test('a GSTIN is checked for its form, state and check character', function (): void {
    expect(Gst::validGstin(GST_TN))->toBeTrue()
        ->and(Gst::validGstin(strtolower(GST_TN)))->toBeTrue()
        ->and(Gst::validGstin('33 AAFCD 9427N1Z9'))->toBeTrue()
        ->and(Gst::validGstin('33AAFCD9427N1Z8'))->toBeFalse()
        ->and(Gst::validGstin('99AAFCD9427N1Z9'))->toBeFalse()
        ->and(Gst::validGstin('33AAFCD9427N1A9'))->toBeFalse()
        ->and(Gst::validGstin(''))->toBeFalse()
        ->and(Gst::validGstin(gstWb()))->toBeTrue()
        ->and(Gst::gstinState(GST_TN))->toBe('33');
});

test('states are found by name, short form, old name or code', function (?string $written, ?string $code): void {
    expect(Gst::stateCode($written))->toBe($code);
})->with([
    ['West Bengal', '19'], ['west bengal ', '19'], ['WB', '19'], ['W.B.', '19'], ['Orissa', '21'], ['Tamil Nadu', '33'],
    ['7', '07'], ['19', '19'], ['Jammu & Kashmir', '01'], ['New Delhi', '07'], ['Narnia', null], ['', null], [null, null],
]);

test('the place of supply decides CGST and SGST or IGST', function (): void {
    $di = gstDi();
    expect(Gst::supply($di, 'IN', 'West Bengal', null))->toBe(['supply' => 'intra', 'pos' => '19'])
        ->and(Gst::supply($di, 'IN', 'Maharashtra', null))->toBe(['supply' => 'inter', 'pos' => '27'])
        // The GSTIN's state wins over the address.
        ->and(Gst::supply($di, 'IN', 'West Bengal', GST_TN))->toBe(['supply' => 'inter', 'pos' => '33'])
        // No state on record: the seller's state (section 12(2), IGST Act).
        ->and(Gst::supply($di, 'IN', '', null))->toBe(['supply' => 'intra', 'pos' => '19'])
        ->and(Gst::supply($di, '', 'Kerala', null))->toBe(['supply' => 'inter', 'pos' => '32'])
        ->and(Gst::supply($di, 'US', 'California', null))->toBe(['supply' => 'export', 'pos' => null])
        // A seller GSTIN from another state moves the seller.
        ->and(Gst::supply($di, 'IN', 'Tamil Nadu', null, GST_TN))->toBe(['supply' => 'intra', 'pos' => '33']);
});

test('a client gets the GST rate and tax name, exports under LUT none', function (): void {
    $di = gstDi(['gst_rate' => '18']);
    $title = null;
    expect(Gst::rateFor($di, gstClient('IN', 'West Bengal'), $title))->toBe(18.0)->and($title)->toBe('CGST + SGST');
    expect(Gst::rateFor($di, gstClient('IN', 'Goa'), $title))->toBe(18.0)->and($title)->toBe('IGST');
    expect(Gst::rateFor($di, gstClient('GB', 'London'), $title))->toBe(0.0)->and($title)->toBe('Export under LUT');

    $di = gstDi(['gst_export' => 'igst', 'gst_rate' => '12']);
    expect(Gst::rateFor($di, gstClient('GB'), $title))->toBe(12.0)->and($title)->toBe('IGST');

    // A seller in a union territory without a legislature charges UTGST.
    $di = gstDi(['gst_state' => '04']);
    expect(Gst::taxName($di, 'intra'))->toBe('CGST + UTGST');
});

test('a client in India needs a valid GSTIN or none', function (): void {
    $di = gstDi();
    Gst::checkClient($di, 'IN', '');
    Gst::checkClient($di, 'IN', GST_TN);
    // Other countries keep their own tax numbers.
    Gst::checkClient($di, 'GB', 'GB123456789');
    $bad = '19ABCDE1234F1Z' . (Gst::checkChar('19ABCDE1234F1Z') === '0' ? '1' : '0');
    expect(fn () => Gst::checkClient($di, 'IN', $bad))->toThrow(InformationException::class)
        ->and(fn () => Gst::checkClient($di, '', 'ABC'))->toThrow(InformationException::class);
    // With GST off nothing is checked.
    Gst::checkClient(gstDi(['gst_enabled' => '0']), 'IN', 'not a gstin');
});

test('the financial year runs from April to March and names the series', function (): void {
    $di = gstDi(['gst_prefix' => 'MLX', 'gst_cn_prefix' => 'CN']);
    expect(Gst::financialYear('2026-04-01'))->toBe('2026-27')
        ->and(Gst::financialYear('2027-03-31 23:59:59'))->toBe('2026-27')
        ->and(Gst::financialYear('2027-04-01'))->toBe('2027-28')
        ->and(Gst::financialYear('2099-12-31'))->toBe('2099-00')
        ->and(Gst::prefix($di, 'invoice', '2026-12-06'))->toBe('MLX/2026-27/')
        ->and(Gst::prefix($di, 'credit', '2027-01-10'))->toBe('CN/2026-27/')
        ->and(Gst::isSeries('MLX/2026-27/'))->toBeTrue()
        ->and(Gst::isSeries('PRO-'))->toBeFalse()
        ->and(Gst::validPrefix('MLX'))->toBeTrue()
        ->and(Gst::validPrefix('MLXX'))->toBeFalse()
        ->and(Gst::validPrefix('M/'))->toBeFalse();
    // The longest number fits GST's 16 characters.
    expect(strlen(Gst::prefix($di, 'invoice', '2026-12-06') . '0001'))->toBeLessThanOrEqual(16);
});

test('amounts are written in Indian words', function (): void {
    expect(Gst::words(1180))->toBe('Rupees One Thousand One Hundred Eighty Only')
        ->and(Gst::words(0))->toBe('Rupees Zero Only')
        ->and(Gst::words(15.5))->toBe('Rupees Fifteen and Fifty Paise Only')
        ->and(Gst::words(123456789.05))->toBe('Rupees Twelve Crore Thirty Four Lakh Fifty Six Thousand Seven Hundred Eighty Nine and Five Paise Only')
        ->and(Gst::words(-100))->toBe('Minus Rupees One Hundred Only');
});

test('an invoice shows its document title, place of supply and tax split', function (): void {
    $di = gstDi(['gst_lut' => 'AD190326000123X']);
    $invoice = [
        'status' => 'unpaid', 'tax' => 180.01, 'taxrate' => '18', 'subtotal' => 1000.05, 'total' => 1180.06, 'currency' => 'INR',
        'seller' => ['company_vat' => gstWb()], 'buyer' => ['country' => 'IN', 'state' => 'West Bengal', 'company_vat' => ''],
        'lines' => [['id' => 5, 'hsn_sac' => '998315']],
    ];
    $view = Gst::view($di, $invoice);
    expect($view['title'])->toBe('Proforma Invoice')
        ->and($view['supply'])->toBe('intra')
        ->and($view['place_of_supply'])->toBe('West Bengal (19)')
        ->and($view['components'])->toBe([['label' => 'CGST', 'rate' => 9.0, 'amount' => 90.01], ['label' => 'SGST', 'rate' => 9.0, 'amount' => 90.0]])
        ->and($view['sac'])->toBe([5 => '998315'])
        ->and($view['words'])->toBe('Rupees One Thousand One Hundred Eighty and Six Paise Only');

    $paid = Gst::view($di, ['status' => 'paid', 'buyer' => ['country' => 'IN', 'state' => 'Kerala']] + $invoice);
    expect($paid['title'])->toBe('Tax Invoice')
        ->and($paid['components'])->toBe([['label' => 'IGST', 'rate' => 18.0, 'amount' => 180.01]]);

    $export = Gst::view($di, ['status' => 'paid', 'tax' => 0, 'taxrate' => '0', 'currency' => 'USD', 'buyer' => ['country' => 'US']] + $invoice);
    expect($export['components'])->toBe([])
        ->and($export['place_of_supply'])->toBe('Outside India (96)')
        ->and($export['words'])->toBeNull()
        ->and($export['notes'][0])->toContain('Letter of Undertaking')->toContain('AD190326000123X');

    expect(Gst::view($di, $invoice, true)['title'])->toBe('Credit Note')
        ->and(Gst::view(gstDi(['gst_enabled' => '0']), $invoice))->toBeNull();
});

test('unknown SAC codes and settings fall back to the defaults', function (): void {
    $di = gstDi(['gst_sac' => 'abc', 'gst_products' => ['3' => '998313', '4' => 'bad'], 'gst_state' => '00', 'gst_rate' => 'x']);
    $settings = Gst::settings($di);
    expect($settings['sac'])->toBe('998315')
        ->and($settings['domain_sac'])->toBe('998319')
        ->and($settings['products'])->toBe([3 => '998313'])
        ->and($settings['state'])->toBe('19')
        ->and($settings['rate'])->toBe(18.0)
        ->and(Gst::sacForItem($di, (object) ['hsn_sac' => '998316']))->toBe('998316')
        ->and(Gst::sacForItem($di, (object) ['type' => 'custom', 'rel_id' => null]))->toBe('998315');
});
