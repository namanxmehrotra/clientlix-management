<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10): the GSTIN lookup in the GST registry through Cashfree (Mod\Invoice\GstinLookup). Cashfree's
 * replies come from a mock HTTP client, in the shape of its documentation's examples.
 */

use Clientlix\Mod\Invoice\Gst;
use Clientlix\Mod\Invoice\GstinLookup;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function Tests\Helpers\container;

function gstinWorld(array $config, array $reply, ?array &$calls): Pimple\Container
{
    $calls = [];
    $di = container();
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn($config);
    $di['mod_service'] = $di->protect(fn (): object => $extension);
    $di['http_client'] = new MockHttpClient(function (string $method, string $url, array $options) use ($reply, &$calls): MockResponse {
        $calls[] = [$url, json_decode((string) $options['body'], true), $options['normalized_headers']['x-client-id'][0] ?? ''];

        return new MockResponse((string) json_encode($reply));
    });

    return $di;
}

test('a registered GSTIN comes back with its legal name, status and state', function (): void {
    $gstin = '18AAICP2912R1Z' . Gst::checkChar('18AAICP2912R1Z');
    $di = gstinWorld(['gstin_lookup_id' => 'CF_ID', 'gstin_lookup_secret' => 'CF_SECRET'], ['reference_id' => 19, 'GSTIN' => $gstin, 'legal_name_of_business' => 'UJJIVAN SMALL FINANCE BANK LIMITED', 'trade_name_of_business' => 'UJJIVAN', 'gst_in_status' => 'Active', 'principal_place_address' => 'Guwahati, Assam 781007', 'date_of_registration' => '2017-07-01', 'valid' => true, 'message' => 'GSTIN Exists'], $calls);

    expect(GstinLookup::lookup($di, strtolower($gstin)))->toMatchArray(['gstin' => $gstin, 'valid' => true, 'legal_name' => 'UJJIVAN SMALL FINANCE BANK LIMITED', 'status' => 'Active', 'state_code' => '18', 'state' => 'Assam'])
        ->and($calls[0][0])->toBe('https://api.cashfree.com/verification/gstin')
        ->and($calls[0][1])->toBe(['GSTIN' => $gstin])
        ->and($calls[0][2])->toBe('x-client-id: CF_ID');
});

test('an unknown GSTIN is not valid; a malformed one or no keys is refused before any call', function (): void {
    $gstin = '22ABCDE1234F1Z' . Gst::checkChar('22ABCDE1234F1Z');
    $di = gstinWorld(['gstin_lookup_id' => 'CF_ID', 'gstin_lookup_secret' => 'S', 'gstin_lookup_sandbox' => '1'], ['reference_id' => 20, 'GSTIN' => $gstin, 'message' => "GSTIN Doesn't Exist"], $calls);
    expect(GstinLookup::lookup($di, $gstin))->toMatchArray(['valid' => false, 'status' => "GSTIN Doesn't Exist"])
        ->and($calls[0][0])->toBe('https://sandbox.cashfree.com/verification/gstin');

    $none = gstinWorld([], [], $calls);
    expect(fn () => GstinLookup::lookup($none, '22ABCDE1234F1ZX'))->toThrow(Clientlix\InformationException::class)
        ->and(fn () => GstinLookup::lookup($none, $gstin))->toThrow(Clientlix\InformationException::class, 'not set up')
        ->and(GstinLookup::configured($none))->toBeFalse()
        ->and($calls)->toBe([]);
});
