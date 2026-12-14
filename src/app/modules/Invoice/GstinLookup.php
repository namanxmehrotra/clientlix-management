<?php

declare(strict_types=1);

namespace Clientlix\Mod\Invoice;

use Clientlix\InformationException;

/**
 * Clientlix (Phase 10): checks a GSTIN against the GST registry and returns the registered business: its legal and
 * trade names, status (Active, Cancelled...), address and state. The format and check character are tested here first
 * (Gst::validGstin()), so only a well-formed GSTIN is looked up. The GST portal itself has no open API, so the lookup
 * goes through Cashfree's Verification API (a paid service, per lookup), with the client ID and secret in the GST
 * settings. Staff look a GSTIN up on the client's page; signed-in clients on their profile (ten an hour).
 */
final class GstinLookup
{
    private const LIVE = 'https://api.cashfree.com/verification/gstin';
    private const SANDBOX = 'https://sandbox.cashfree.com/verification/gstin';

    /** Whether the lookup is set up (a client ID and secret saved). */
    public static function configured(\Pimple\Container $di): bool
    {
        [$id, $secret] = self::keys($di);

        return $id !== '' && $secret !== '';
    }

    /**
     * The registry's record of $gstin.
     *
     * @return array{gstin: string, valid: bool, legal_name: string, trade_name: string, status: string, address: string, state_code: string, state: string, registered_on: string, taxpayer_type: string}
     */
    public static function lookup(\Pimple\Container $di, string $gstin): array
    {
        $gstin = Gst::normalizeGstin($gstin);
        if (!Gst::validGstin($gstin)) {
            throw new InformationException('This is not a valid GSTIN: check its 15 characters.');
        }
        [$id, $secret, $sandbox] = self::keys($di);
        if ($id === '' || $secret === '') {
            throw new InformationException('The GSTIN lookup is not set up. Add the Cashfree client ID and secret in Invoices settings, GST.');
        }
        try {
            $reply = $di['http_client']->request('POST', $sandbox ? self::SANDBOX : self::LIVE, [
                'timeout' => 20,
                'headers' => ['x-client-id' => $id, 'x-client-secret' => $secret, 'accept' => 'application/json'],
                'json' => ['GSTIN' => $gstin],
            ])->toArray(false);
        } catch (\Throwable $e) {
            throw new InformationException('The GST registry could not be reached. Try again later.');
        }
        if (isset($reply['code']) && !isset($reply['GSTIN'])) {
            throw new InformationException('The GSTIN lookup failed: :error', [':error' => (string) ($reply['message'] ?? $reply['code'])]);
        }
        $state = (string) substr($gstin, 0, 2);

        return [
            'gstin' => $gstin,
            'valid' => ($reply['valid'] ?? false) === true,
            'legal_name' => trim((string) ($reply['legal_name_of_business'] ?? '')),
            'trade_name' => trim((string) ($reply['trade_name_of_business'] ?? '')),
            'status' => trim((string) ($reply['gst_in_status'] ?? ($reply['message'] ?? ''))),
            'address' => trim((string) ($reply['principal_place_address'] ?? '')),
            'state_code' => $state,
            'state' => Gst::STATES[$state] ?? '',
            'registered_on' => (string) ($reply['date_of_registration'] ?? ''),
            'taxpayer_type' => (string) ($reply['taxpayer_type'] ?? ''),
        ];
    }

    /** @return array{0: string, 1: string, 2: bool} */
    private static function keys(\Pimple\Container $di): array
    {
        try {
            $config = $di['mod_service']('extension')->getConfig('mod_invoice');
        } catch (\Throwable) {
            $config = [];
        }

        return [trim((string) ($config['gstin_lookup_id'] ?? '')), trim((string) ($config['gstin_lookup_secret'] ?? '')), !empty($config['gstin_lookup_sandbox'])];
    }
}
