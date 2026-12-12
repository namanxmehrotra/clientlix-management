<?php

declare(strict_types=1);
/**
 * Copyright 2026 Medialix Communications LLP
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Clientlix\Mod\Invoice;

/**
 * Clientlix: Indian GST invoicing (Invoices settings → GST).
 *
 * With GST on, a client's tax comes from here instead of the tax rules (ServiceTax::getLocationTaxRate()):
 * - a client in India pays the GST rate (18% by default); in the seller's own state it is split into CGST and SGST
 *   (UTGST for a seller in a union territory without a legislature), in any other state it is IGST. The place of
 *   supply is the state of the client's GSTIN, else the state of its address, else the seller's state (section 12(2)
 *   of the IGST Act: no address on record);
 * - a client outside India is an export of services: zero-rated under a Letter of Undertaking (no tax, the LUT
 *   statement on the invoice), or IGST when exports pay tax.
 * An unpaid invoice is a proforma invoice. When it is paid it becomes a tax invoice numbered in the financial year's
 * series, "<prefix>/<year>-<yy>/<0001>" (16 characters at most, rule 46(b)), which starts again every 1 April: each
 * year's prefix has its own counter (Clientlix\NumberSeries::take()). Credit notes have a series of their own.
 * Each line shows its SAC code: the product's, else the default (domains have their own default); a paid invoice
 * keeps the codes it had when it was paid (invoice_item.hsn_sac).
 *
 * The settings are in the mod_invoice extension config (encrypted with the rest of it); the seller's GSTIN is the
 * company tax number (company_vat_number), which the invoices already copy.
 */
final class Gst
{
    /** GST state codes (the first two digits of a GSTIN). */
    public const array STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh',
        '05' => 'Uttarakhand', '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh',
        '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur',
        '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal',
        '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh',
        '97' => 'Other Territory',
    ];

    /** Union territories without a legislature: UTGST instead of SGST within them. */
    private const array UT = ['04', '26', '31', '35', '38'];

    /** Other names people write for a state (lower case, letters only). */
    private const array ALIASES = [
        'wb' => '19', 'westbengal' => '19', 'bengal' => '19', 'paschimbanga' => '19', 'paschimbangla' => '19',
        'newdelhi' => '07', 'nctofdelhi' => '07', 'delhincr' => '07', 'dl' => '07',
        'orissa' => '21', 'pondicherry' => '34', 'uttaranchal' => '05', 'jk' => '01', 'jammukashmir' => '01',
        'jammuandkashmir' => '01', 'up' => '09', 'mp' => '23', 'ap' => '37', 'tn' => '33', 'ka' => '29', 'mh' => '27',
        'tg' => '36', 'ts' => '36', 'hp' => '02', 'uk' => '05', 'gj' => '24', 'rj' => '08', 'kl' => '32', 'hr' => '06',
        'pb' => '03', 'br' => '10', 'jh' => '20', 'od' => '21', 'cg' => '22', 'chhatisgarh' => '22', 'as' => '18',
        'damananddiu' => '26', 'dadraandnagarhaveli' => '26', 'dnhdd' => '26', 'andamanandnicobar' => '35',
        'andamannicobar' => '35', 'an' => '35',
    ];

    public const string DEFAULT_SAC = '998315';
    public const string DEFAULT_DOMAIN_SAC = '998319';
    private const string GSTIN_CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** @var array<int, array> settings per DI container, read once per request */
    private static array $cache = [];

    /**
     * The GST settings: enabled, state (seller's state code), rate, export ('lut' or 'igst'), lut (the LUT's ARN),
     * prefix and cn_prefix (number series), sac, domain_sac and products (product id => SAC).
     */
    public static function settings(\Pimple\Container $di): array
    {
        $key = spl_object_id($di);
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        try {
            $config = $di['mod_service']('extension')->getConfig('mod_invoice');
        } catch (\Throwable) {
            $config = [];
        }
        $products = [];
        foreach ((array) ($config['gst_products'] ?? []) as $id => $code) {
            if (is_numeric($id) && is_string($code) && self::validSac($code)) {
                $products[(int) $id] = $code;
            }
        }
        $state = (string) ($config['gst_state'] ?? '19');

        return self::$cache[$key] = [
            'enabled' => ($config['gst_enabled'] ?? '0') === '1' || ($config['gst_enabled'] ?? null) === true,
            'state' => isset(self::STATES[$state]) ? $state : '19',
            'rate' => is_numeric($config['gst_rate'] ?? null) ? (float) $config['gst_rate'] : 18.0,
            'export' => ($config['gst_export'] ?? 'lut') === 'igst' ? 'igst' : 'lut',
            'lut' => (string) ($config['gst_lut'] ?? ''),
            'prefix' => (string) (($config['gst_prefix'] ?? '') ?: 'INV'),
            'cn_prefix' => (string) (($config['gst_cn_prefix'] ?? '') ?: 'CN'),
            'sac' => self::validSac((string) ($config['gst_sac'] ?? '')) ? (string) $config['gst_sac'] : self::DEFAULT_SAC,
            'domain_sac' => self::validSac((string) ($config['gst_domain_sac'] ?? '')) ? (string) $config['gst_domain_sac'] : self::DEFAULT_DOMAIN_SAC,
            'products' => $products,
        ];
    }

    /** Forgets the settings read in this request (after they are saved). */
    public static function forget(\Pimple\Container $di): void
    {
        unset(self::$cache[spl_object_id($di)]);
    }

    public static function enabled(\Pimple\Container $di): bool
    {
        return self::settings($di)['enabled'];
    }

    // ----- GSTIN and states -------------------------------------------------------------------------------------

    /** A GSTIN in upper case without spaces. */
    public static function normalizeGstin(?string $gstin): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', (string) $gstin));
    }

    /** True for a well-formed GSTIN with the right check character and a known state code. */
    public static function validGstin(?string $gstin): bool
    {
        $gstin = self::normalizeGstin($gstin);
        if (preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin) !== 1 || !isset(self::STATES[substr($gstin, 0, 2)])) {
            return false;
        }

        return self::checkChar(substr($gstin, 0, 14)) === $gstin[14];
    }

    /** The GSTIN check character of its first 14 characters (base 36, factors 1 and 2 by turns). */
    public static function checkChar(string $first14): string
    {
        $sum = 0;
        for ($i = 0; $i < 14; ++$i) {
            $product = strpos(self::GSTIN_CHARS, $first14[$i]) * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($product, 36) + $product % 36;
        }

        return self::GSTIN_CHARS[(36 - $sum % 36) % 36];
    }

    /** The state code of a valid GSTIN, else null. */
    public static function gstinState(?string $gstin): ?string
    {
        return self::validGstin($gstin) ? substr(self::normalizeGstin($gstin), 0, 2) : null;
    }

    /** The state code of a state as people write it ("West Bengal", "WB", "19", "Orissa"), else null. */
    public static function stateCode(?string $state): ?string
    {
        $state = trim((string) $state);
        if ($state === '') {
            return null;
        }
        if (preg_match('/^\d{1,2}$/', $state) === 1) {
            $code = str_pad($state, 2, '0', STR_PAD_LEFT);

            return isset(self::STATES[$code]) ? $code : null;
        }
        $key = (string) preg_replace('/[^a-z]/', '', str_replace('&', 'and', mb_strtolower($state)));
        foreach (self::STATES as $code => $name) {
            if ((string) preg_replace('/[^a-z]/', '', mb_strtolower($name)) === $key) {
                // PHP keeps "19" as the integer key 19.
                return sprintf('%02d', $code);
            }
        }

        return self::ALIASES[$key] ?? null;
    }

    /** "West Bengal (19)". */
    public static function stateLabel(string $code): string
    {
        return (self::STATES[$code] ?? $code) . ' (' . $code . ')';
    }

    /** The seller's state: its GSTIN's when that is valid, else the GST setting. */
    public static function sellerState(\Pimple\Container $di, ?string $sellerGstin = null): string
    {
        return self::gstinState($sellerGstin) ?? self::settings($di)['state'];
    }

    /**
     * How a buyer is taxed: ['supply' => 'intra'|'inter'|'export', 'pos' => state code or null (exports)].
     * A buyer with no country is treated as one in India.
     */
    public static function supply(\Pimple\Container $di, ?string $country, ?string $state, ?string $gstin, ?string $sellerGstin = null): array
    {
        $country = strtoupper(trim((string) $country));
        if ($country !== '' && $country !== 'IN') {
            return ['supply' => 'export', 'pos' => null];
        }
        $seller = self::sellerState($di, $sellerGstin);
        $pos = self::gstinState($gstin) ?? self::stateCode($state) ?? $seller;

        return ['supply' => $pos === $seller ? 'intra' : 'inter', 'pos' => $pos];
    }

    /** The tax name of a supply, as saved on an invoice. */
    public static function taxName(\Pimple\Container $di, string $supply, ?string $sellerGstin = null): string
    {
        return match ($supply) {
            'intra' => in_array(self::sellerState($di, $sellerGstin), self::UT, true) ? 'CGST + UTGST' : 'CGST + SGST',
            'inter' => 'IGST',
            default => self::settings($di)['export'] === 'igst' ? 'IGST' : 'Export under LUT',
        };
    }

    /** A client's GST rate (sets $title to the tax name): ServiceTax::getLocationTaxRate() with GST on. */
    public static function rateFor(\Pimple\Container $di, \Model_Client $client, &$title = null): float
    {
        $settings = self::settings($di);
        $supply = self::supply($di, $client->country, $client->state, $client->company_vat);
        $title = self::taxName($di, $supply['supply']);
        if ($supply['supply'] === 'export' && $settings['export'] === 'lut') {
            return 0.0;
        }

        return $settings['rate'];
    }

    /** Throws when a client in India has a tax number that is not a valid GSTIN (profile and staff saves). */
    public static function checkClient(\Pimple\Container $di, ?string $country, ?string $gstin): void
    {
        if (!self::enabled($di) || trim((string) $gstin) === '') {
            return;
        }
        $country = strtoupper(trim((string) $country));
        if (($country === '' || $country === 'IN') && !self::validGstin($gstin)) {
            throw new \Clientlix\InformationException('The GSTIN is not valid. A GSTIN has 15 characters, for example 19ABCDE1234F1Z5.');
        }
    }

    // ----- SAC codes ---------------------------------------------------------------------------------------------

    public static function validSac(string $code): bool
    {
        return preg_match('/^[0-9]{4,8}$/', $code) === 1;
    }

    /** An invoice line's SAC code: the one it kept when paid, else its product's, else the default. */
    public static function sacForItem(\Pimple\Container $di, object $item): string
    {
        $kept = trim((string) ($item->hsn_sac ?? ''));
        if ($kept !== '') {
            return $kept;
        }
        $settings = self::settings($di);
        if (($item->type ?? null) === \Model_InvoiceItem::TYPE_ORDER && is_numeric($item->rel_id ?? null)) {
            $row = $di['dbal']->fetchAssociative('SELECT o.product_id, o.service_type FROM client_order o WHERE o.id = ?', [(int) $item->rel_id]);
            if ($row !== false) {
                if (isset($settings['products'][(int) $row['product_id']])) {
                    return $settings['products'][(int) $row['product_id']];
                }
                if ($row['service_type'] === 'domain') {
                    return $settings['domain_sac'];
                }
            }
        }

        return $settings['sac'];
    }

    /** Keeps each line's SAC code on a paid invoice, so later product changes leave it as it was. */
    public static function freeze(\Pimple\Container $di, int $invoiceId): void
    {
        foreach ($di['db']->find('InvoiceItem', 'invoice_id = ?', [$invoiceId]) as $item) {
            if (trim((string) ($item->hsn_sac ?? '')) === '') {
                $di['dbal']->executeStatement('UPDATE invoice_item SET hsn_sac = ? WHERE id = ?', [self::sacForItem($di, $item), (int) $item->id]);
            }
        }
    }

    // ----- number series ---------------------------------------------------------------------------------------

    /** "2026-27": the Indian financial year (1 April to 31 March) of a date. */
    public static function financialYear(?string $date = null): string
    {
        $time = $date !== null && $date !== '' ? strtotime($date) : time();
        $year = (int) date('Y', $time ?: time());
        if ((int) date('n', $time ?: time()) < 4) {
            --$year;
        }

        return $year . '-' . substr((string) ($year + 1), -2);
    }

    /** The prefix of the year's tax invoices or credit notes ($kind 'invoice' or 'credit'): "INV/2026-27/". */
    public static function prefix(\Pimple\Container $di, string $kind, ?string $date = null): string
    {
        $settings = self::settings($di);

        return ($kind === 'credit' ? $settings['cn_prefix'] : $settings['prefix']) . '/' . self::financialYear($date) . '/';
    }

    /** True for a prefix of a GST series ("INV/2026-27/"): its numbers have four digits. */
    public static function isSeries(?string $serie): bool
    {
        return preg_match('#^[A-Za-z0-9]{1,3}/\d{4}-\d{2}/$#', (string) $serie) === 1;
    }

    /** A series prefix the settings accept: 1 to 3 letters or digits (16 characters with the year and number). */
    public static function validPrefix(string $prefix): bool
    {
        return preg_match('/^[A-Za-z0-9]{1,3}$/', $prefix) === 1;
    }

    // ----- what an invoice shows -------------------------------------------------------------------------------

    /**
     * The GST details of an invoice (Service::toApiArray() result): null with GST off. title, number label,
     * seller and buyer GSTIN, the seller's state and the place of supply, the supply kind, the tax components
     * (label, rate, amount), the lines' SAC codes by line id, the amount in words and the statements to print.
     */
    public static function view(\Pimple\Container $di, array $invoice, bool $creditNote = false, ?float $taxable = null): ?array
    {
        if (!self::enabled($di)) {
            return null;
        }
        $settings = self::settings($di);
        $buyer = $invoice['buyer'] ?? [];
        $sellerGstin = self::normalizeGstin($invoice['seller']['company_vat'] ?? '');
        $buyerGstin = self::normalizeGstin($buyer['company_vat'] ?? '');
        $supply = self::supply($di, $buyer['country'] ?? null, $buyer['state'] ?? null, $buyerGstin, $sellerGstin);
        $seller = self::sellerState($di, $sellerGstin);
        $tax = round((float) ($invoice['tax'] ?? 0), 2);
        $rate = (float) ($invoice['taxrate'] ?? 0);
        $paid = in_array($invoice['status'] ?? '', [\Model_Invoice::STATUS_PAID, \Model_Invoice::STATUS_REFUNDED], true);

        $components = [];
        if ($rate > 0) {
            if ($supply['supply'] === 'intra') {
                $half = round($tax / 2, 2);
                $second = in_array($seller, self::UT, true) ? 'UTGST' : 'SGST';
                $components = [['label' => 'CGST', 'rate' => $rate / 2, 'amount' => $half], ['label' => $second, 'rate' => $rate / 2, 'amount' => round($tax - $half, 2)]];
            } else {
                $components = [['label' => 'IGST', 'rate' => $rate, 'amount' => $tax]];
            }
        }

        $notes = [];
        if ($supply['supply'] === 'export') {
            $notes[] = $rate > 0
                ? 'Supply meant for export on payment of integrated tax.'
                : 'Supply meant for export under Letter of Undertaking without payment of integrated tax.' . ($settings['lut'] !== '' ? ' LUT ARN: ' . $settings['lut'] . '.' : '');
        }
        $notes[] = 'Tax payable under reverse charge: No.';

        $sac = [];
        foreach ($invoice['lines'] ?? [] as $line) {
            $sac[$line['id']] = (string) ($line['hsn_sac'] ?? '');
        }

        return [
            'title' => $creditNote ? 'Credit Note' : ($paid ? 'Tax Invoice' : 'Proforma Invoice'),
            'seller_gstin' => $sellerGstin,
            'buyer_gstin' => $buyerGstin,
            'seller_state' => self::stateLabel($seller),
            'supply' => $supply['supply'],
            'place_of_supply' => $supply['pos'] !== null ? self::stateLabel($supply['pos']) : 'Outside India (96)',
            'components' => $components,
            'taxable' => round($taxable ?? (float) ($invoice['subtotal'] ?? 0), 2),
            'sac' => $sac,
            'words' => strtoupper((string) ($invoice['currency'] ?? '')) === 'INR' ? self::words((float) ($invoice['total'] ?? 0)) : null,
            'notes' => $notes,
        ];
    }

    /** An amount in rupees in words, the Indian way: "Rupees One Lakh Twenty Thousand and Fifty Paise Only". */
    public static function words(float $amount): string
    {
        $negative = $amount < 0;
        $amount = round(abs($amount), 2);
        $rupees = (int) floor($amount);
        $paise = (int) round(($amount - $rupees) * 100);
        $text = 'Rupees ' . ($rupees === 0 ? 'Zero' : self::spell($rupees));
        if ($paise > 0) {
            $text .= ' and ' . self::spell($paise) . ' Paise';
        }

        return ($negative ? 'Minus ' : '') . $text . ' Only';
    }

    private static function spell(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
            'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = static fn (int $n): string => $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$unit, $name]) {
            if ($n >= $unit) {
                $count = intdiv($n, $unit);
                $parts[] = ($unit === 10000000 ? self::spell($count) : $two($count)) . ' ' . $name;
                $n %= $unit;
            }
        }
        if ($n > 0) {
            $parts[] = $two($n);
        }

        return implode(' ', $parts);
    }
}
