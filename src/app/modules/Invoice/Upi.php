<?php

declare(strict_types=1);

namespace Clientlix\Mod\Invoice;

use Clientlix\QrCode;

/**
 * Clientlix (Phase 10, #64): UPI on invoices. With the business UPI ID (VPA) set in the invoice settings, an unpaid
 * rupee invoice shows a UPI QR code and a "pay with a UPI app" link for the balance due, on the invoice page and its
 * PDF. Any UPI app (Google Pay, PhonePe, Paytm, BHIM, a bank app) pays it; the money lands in the business account
 * directly, so staff confirm it like a bank transfer (Mark as paid), with the UPI reference (UTR).
 */
final class Upi
{
    /** A UPI ID: a handle, "@", and the bank or app's name, as NPCI allows. */
    public static function validVpa(string $vpa): bool
    {
        return preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{1,255}@[a-zA-Z][a-zA-Z0-9.-]{1,63}$/', $vpa) === 1;
    }

    /** @return array{vpa: string, name: string} the saved UPI ID and payee name (mod_invoice settings) */
    public static function settings(\Pimple\Container $di): array
    {
        try {
            $config = $di['mod_service']('extension')->getConfig('mod_invoice');
        } catch (\Throwable) {
            $config = [];
        }
        $vpa = trim((string) ($config['upi_vpa'] ?? ''));

        return ['vpa' => self::validVpa($vpa) ? $vpa : '', 'name' => trim((string) ($config['upi_name'] ?? ''))];
    }

    /**
     * The UPI payment link for an amount: upi://pay with the payee, the amount in rupees and a note naming the invoice
     * (the NPCI deep link specification, which every UPI app reads from a QR code).
     */
    public static function link(string $vpa, string $name, float $amount, string $note): string
    {
        $query = [
            'pa' => $vpa,
            'pn' => mb_substr($name, 0, 50),
            'am' => number_format($amount, 2, '.', ''),
            'cu' => 'INR',
            'tn' => mb_substr($note, 0, 50),
        ];

        // The "@" of the UPI ID stays as it is: some UPI apps do not read it encoded.
        return 'upi://pay?' . str_replace('%40', '@', http_build_query(array_filter($query, static fn (string $v): bool => $v !== ''), '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * The UPI payment for an invoice, or null when there is none: no UPI ID saved, not in rupees, not unpaid, or nothing
     * due. The QR code is an SVG drawn on the server, so it shows without scripts and prints on the PDF.
     *
     * @return array{vpa: string, name: string, amount: float, link: string, svg: string}|null
     */
    public static function forInvoice(\Pimple\Container $di, \Model_Invoice $invoice): ?array
    {
        $settings = self::settings($di);
        if ($settings['vpa'] === '' || strtoupper((string) $invoice->currency) !== 'INR' || $invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            return null;
        }
        try {
            $due = (float) $di['mod_service']('Invoice')->getBalanceDue($invoice);
        } catch (\Throwable) {
            return null;
        }
        if ($due <= 0) {
            return null;
        }
        $name = $settings['name'] !== '' ? $settings['name'] : (string) ($di['mod_service']('system')->getCompany()['name'] ?? '');
        $number = Statement::number($di['dbal'], ['id' => (int) $invoice->id, 'serie' => $invoice->serie, 'nr' => $invoice->nr]);
        $link = self::link($settings['vpa'], $name, $due, 'Invoice ' . $number);

        return ['vpa' => $settings['vpa'], 'name' => $name, 'amount' => round($due, 2), 'link' => $link, 'svg' => QrCode::svg($link, 4)];
    }
}
