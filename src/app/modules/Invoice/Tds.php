<?php

declare(strict_types=1);

namespace Clientlix\Mod\Invoice;

use Clientlix\InformationException;

/**
 * TDS (Phase 10, #65): a business client in India deducts tax at source (TDS) from what it pays and deposits it with
 * the government in the seller's name (Form 16A, then 26AS). Staff record the deduction on the invoice (Invoices →
 * Manage → Record TDS): the TDS is credited to the client's balance and applied to the invoice at once, so the
 * invoice is due the net amount, and is paid once the client pays the rest (or at once when the TDS covers it all).
 *
 * The rate is taken on the value before GST (CBDT circular 23/2017, GST shown separately), rounded to the rupee
 * (section 288B). The record (mod_clientlix_tds: section, rate, amount, PAN, certificate) feeds the TDS Register report
 * (Reports.php), to match against Form 26AS.
 */
final class Tds
{
    /** Common sections => [label, rate %]. 'other' takes an amount. */
    public const SECTIONS = [
        '194J_prof' => ['194J professional fees', 10.0],
        '194J_tech' => ['194J technical services', 2.0],
        '194C_ind' => ['194C contract (individual/HUF)', 1.0],
        '194C_other' => ['194C contract (others)', 2.0],
        '194H' => ['194H commission', 2.0],
        '194I_rent' => ['194I rent (land, building)', 10.0],
        '194Q' => ['194Q purchase of goods', 0.1],
        'other' => ['Other', 0.0],
    ];

    public const TABLE = 'mod_clientlix_tds';

    /** The PAN in a GSTIN (characters 3 to 12), or null. */
    public static function panFromGstin(?string $gstin): ?string
    {
        return Gst::validGstin($gstin) ? substr(Gst::normalizeGstin($gstin), 2, 10) : null;
    }

    public static function validPan(string $pan): bool
    {
        return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $pan) === 1;
    }

    /** The TDS on the invoice's value before tax at a rate, rounded to the rupee. */
    public static function amountFor(float $taxable, float $rate): float
    {
        return (float) round($taxable * $rate / 100, 0);
    }

    /**
     * Records TDS on an unpaid invoice: `section` (SECTIONS), `amount` (with "other", or to override), `pan`
     * (default: the client's GSTIN's), `certificate` (Form 16A number, optional). Returns the record.
     */
    public static function record(\Pimple\Container $di, \Model_Invoice $invoice, array $data, int $adminId): array
    {
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            throw new InformationException('TDS can only be recorded on an unpaid invoice.');
        }
        $db = $di['dbal'];
        if ($db->fetchOne('SELECT 1 FROM ' . self::TABLE . ' WHERE invoice_id = ?', [$invoice->id]) !== false) {
            throw new InformationException('TDS is already recorded on this invoice.');
        }
        $section = (string) ($data['section'] ?? '');
        if (!isset(self::SECTIONS[$section])) {
            throw new InformationException('Choose the TDS section.');
        }
        $service = $di['mod_service']('Invoice');
        $taxable = round((float) $service->getTotal($invoice), 2);
        $rate = self::SECTIONS[$section][1];
        $given = trim((string) ($data['amount'] ?? ''));
        $amount = $given !== '' ? round((float) $given, 2) : ($rate > 0 ? self::amountFor($taxable, $rate) : 0.0);
        if ($given !== '' && !is_numeric($given)) {
            throw new InformationException('Enter the TDS amount as a number.');
        }
        $due = $service->getBalanceDue($invoice);
        if ($amount <= 0) {
            throw new InformationException('Enter an amount greater than zero.');
        }
        if ($amount > $due) {
            throw new InformationException('The TDS is more than the balance due (:due).', [':due' => number_format($due, 2, '.', '')]);
        }
        $pan = strtoupper(trim((string) ($data['pan'] ?? '')));
        $pan = $pan !== '' ? $pan : (string) self::panFromGstin((string) $invoice->buyer_company_vat);
        if ($pan !== '' && !self::validPan($pan)) {
            throw new InformationException('The PAN is not valid. A PAN has 10 characters, for example ABCDE1234F.');
        }
        $certificate = mb_substr(trim((string) ($data['certificate'] ?? '')), 0, 64);

        $client = $di['db']->getExistingModelById('Client', (int) $invoice->client_id, 'Client not found');
        $number = Statement::number($db, ['id' => (int) $invoice->id, 'serie' => $invoice->serie, 'nr' => $invoice->nr]);
        $di['mod_service']('Client')->addFunds($client, $amount, sprintf('TDS u/s %s on invoice %s', strtok($section, '_'), $number), ['type' => 'tds', 'rel_id' => (string) $invoice->id]);
        $service->applyCredit($invoice, $amount);

        $row = [
            'invoice_id' => (int) $invoice->id,
            'client_id' => (int) $invoice->client_id,
            'section' => $section,
            'rate' => $given === '' ? $rate : null,
            'amount' => $amount,
            'taxable' => $taxable,
            'pan' => $pan === '' ? null : $pan,
            'certificate' => $certificate === '' ? null : $certificate,
            'admin_id' => $adminId,
            'created_at' => date('Y-m-d H:i:s'),
        ];
        $db->insert(self::TABLE, $row);
        $di['logger']->info('Recorded TDS of %s %s u/s %s on invoice #%s', $amount, $invoice->currency, $section, $invoice->id);

        return $row;
    }

    /** The TDS recorded on an invoice, or null. */
    public static function forInvoice(\Pimple\Container $di, int $invoiceId): ?array
    {
        try {
            $row = $di['dbal']->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE invoice_id = ?', [$invoiceId]);
        } catch (\Throwable) {
            return null;
        }

        return $row === false ? null : $row + ['label' => self::SECTIONS[$row['section']][0] ?? $row['section']];
    }

    /** Sections for the form: key => "label (rate%)". */
    public static function options(): array
    {
        $out = [];
        foreach (self::SECTIONS as $key => [$label, $rate]) {
            $out[$key] = $rate > 0 ? sprintf('%s (%s%%)', $label, rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.')) : $label;
        }

        return $out;
    }
}
