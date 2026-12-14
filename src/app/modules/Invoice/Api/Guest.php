<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

/**
 * Invoice processing.
 */

namespace Clientlix\Mod\Invoice\Api;

use Clientlix\Mod\Invoice\InvoiceOperation;
use Clientlix\Site;
use Clientlix\Validation\Api\RequiredParams;

class Guest extends \Clientlix\Api\AbstractApi
{
    /**
     * Get invoice details.
     *
     * @return array
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed'])]
    public function get($data)
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            // Clientlix core patch: 404 (was 4001, a server error on the invoice page) for a malformed link.
            throw new \Clientlix\InformationException('Invalid invoice hash', null, 404);
        }

        $this->limitUnlessOwner('invoice_get', (string) $data['hash']);

        $model = $this->getDi()['db']->findOne('Invoice', 'hash = :hash', ['hash' => $data['hash']]);
        if (!$model) {
            throw new \Clientlix\InformationException('Invoice was not found', null, 404);
        }
        $service = $this->getService();
        $service->checkInvoiceAuth($model, InvoiceOperation::READ);

        return $service->toApiArray($model, true, $this->getIdentity());
    }

    /**
     * Get list of available payment gateways to pay for invoices.
     *
     * @optional string $format - if format is "pairs" then id=>name values are returned
     *
     * @return array
     */
    public function gateways($data)
    {
        $gatewayService = $this->getDi()['mod_service']('Invoice', 'PayGateway');

        return $gatewayService->getActive($data);
    }

    /**
     * Process invoice for selected gateway. Returned result can be processed
     * to redirect or to show required information. Returned result depends
     * on payment gateway.
     *
     * Tries to detect if invoice can be subscribed and if payment gateway supports subscriptions
     * uses subscription payment.
     *
     * @optional bool $auto_redirect - should payment adapter automatically redirect client or just print pay now button
     *
     * @return array
     *
     * @throws \Clientlix\Exception
     */
    public function payment($data)
    {
        if (empty($data['hash'])) {
            throw new \Clientlix\Exception('Invoice hash not passed. Missing param hash', null, 810);
        }

        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            throw new \Clientlix\Exception('Invalid invoice hash', null, 4001);
        }

        if (empty($data['gateway_id'])) {
            throw new \Clientlix\InformationException('Payment method not found. Missing param gateway_id', null, 811);
        }

        $this->limitUnlessOwner('invoice_payment', (string) $data['hash']);

        return $this->getService()->processInvoice($data);
    }

    /**
     * Clientlix core patch: the payment method picked on the invoice page becomes the invoice's, with its fee (GatewayFees::choose()).
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed', 'gateway_id' => 'Payment method not found. Missing param gateway_id'])]
    public function choose_gateway($data): bool
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            throw new \Clientlix\Exception('Invalid invoice hash', null, 4001);
        }
        $this->limitUnlessOwner('invoice_payment', (string) $data['hash']);
        $invoice = $this->getDi()['db']->findOne('Invoice', 'hash = ?', [(string) $data['hash']]);
        if (!$invoice instanceof \Model_Invoice) {
            throw new \Clientlix\InformationException('Invoice not found', null, 812);
        }
        $this->getService()->checkInvoiceAuth($invoice, InvoiceOperation::PAYMENT);
        \Clientlix\Mod\Invoice\GatewayFees::choose($this->getDi(), $invoice, (int) $data['gateway_id']);

        return true;
    }

    /**
     * Clientlix (Phase 10, #64): the UPI QR code and link for an unpaid rupee invoice (`hash`), or null (Invoice/Upi.php).
     */
    public function upi($data): ?array
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) ($data['hash'] ?? ''))) {
            throw new \Clientlix\Exception('Invalid invoice hash', null, 4001);
        }
        $this->limitUnlessOwner('invoice_details', (string) $data['hash']);
        $di = $this->getDi();
        $invoice = $di['db']->findOne('Invoice', 'hash = ? AND approved = 1', [(string) $data['hash']]);
        if (!$invoice instanceof \Model_Invoice) {
            return null;
        }
        $this->getService()->checkInvoiceAuth($invoice, InvoiceOperation::PAYMENT);

        return \Clientlix\Mod\Invoice\Upi::forInvoice($di, $invoice);
    }

    /**
     * Clientlix core patch (GitHub #41): a manual method's transfer details on the invoice link, without signing in, for
     * whoever may pay the invoice from it (as online gateways can). Empty for an invoice not waiting for payment or a
     * method that takes no transfers. The receipt upload still needs signing in (Api\Client::receipt_send()).
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed', 'gateway_id' => 'Payment method not found. Missing param gateway_id'])]
    public function payment_details($data): string
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            throw new \Clientlix\Exception('Invalid invoice hash', null, 4001);
        }
        $this->limitUnlessOwner('invoice_details', (string) $data['hash']);
        $di = $this->getDi();
        $invoice = $di['db']->findOne('Invoice', 'hash = ?', [(string) $data['hash']]);
        if (!$invoice instanceof \Model_Invoice) {
            throw new \Clientlix\InformationException('Invoice not found', null, 812);
        }
        $this->getService()->checkInvoiceAuth($invoice, InvoiceOperation::PAYMENT);
        try {
            // Clientlix core patch: only a method the invoice's site offers (Clientlix\Site::visible()).
            $gateway = \Clientlix\Mod\Invoice\Receipts::manualGateway($di, (int) $data['gateway_id'], $invoice);
        } catch (\Clientlix\InformationException) {
            return '';
        }
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            return '';
        }

        return (string) $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway)->getHtml($di['api_system'], (int) $invoice->id, false);
    }

    /**
     * Get whether the client add funds feature is enabled, or not.
     */
    public function funds_enabled(): bool
    {
        return $this->getService()->isFundsEnabled();
    }

    /**
     * Generates PDF for given invoice.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed'])]
    public function pdf($data)
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            throw new \Clientlix\Exception('Invalid invoice hash', null, 4001);
        }

        $this->limitUnlessOwner('invoice_pdf', (string) $data['hash']);

        return $this->getService()->generatePDF($data['hash'], $this->getIdentity());
    }

    /**
     * Clientlix: payment methods for an amount, as the theme's payment cards show them (see
     * Receipts::paymentMethods()). With an unpaid invoice's `hash`, each method's total is that invoice's
     * balance with the method's gateway fee.
     */
    public function payment_methods($data): array
    {
        $amount = filter_var($data['amount'] ?? 0, FILTER_VALIDATE_FLOAT);
        $currency = strtoupper((string) ($data['currency'] ?? ''));
        if ($amount === false || $amount < 0 || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \Clientlix\InformationException('Amount or currency is not valid.');
        }

        $invoice = isset($data['hash']) ? $this->getDi()['db']->findOne('Invoice', 'hash = ? AND status = ?', [(string) $data['hash'], \Model_Invoice::STATUS_UNPAID]) : null;

        // Clientlix: taxed: the taxed lines of an order before tax (the cart page), for the tax of a taxed fee.
        $taxed = filter_var($data['taxed'] ?? null, FILTER_VALIDATE_FLOAT);

        // Clientlix core patch: another site's invoice is not read on a site that keeps its records apart (Clientlix\Site::recordScope()).
        return \Clientlix\Mod\Invoice\Receipts::paymentMethods($this->getDi(), (float) $amount, $currency, (bool) ($data['subscribable'] ?? false), $invoice instanceof \Model_Invoice && strtoupper((string) $invoice->currency) === $currency && \Clientlix\Site::recordInScope($this->getDi(), 'invoice', (int) $invoice->id) ? $invoice : null, $taxed === false ? null : max(0.0, $taxed));
    }

    /**
     * Clientlix: a quote by its link (Quotes.php), as its page shows it: no admin notes. `mine`:
     * the signed-in client is the one it is for; `invoice_url` then opens the invoice it made.
     */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_get($data): array
    {
        $di = $this->getDi();
        $quote = $this->quoteByHash($data);
        $mine = $quote['client_id'] !== null && $quote['client_id'] === $this->signedInClient();
        $invoiceHash = $mine && $quote['invoice_id'] !== null ? $di['db']->getCell('SELECT hash FROM invoice WHERE id = :id', [':id' => $quote['invoice_id']]) : null;

        // The tax rule's name in the page language (forum #172).
        $quote['taxname'] = \Clientlix\Mod\Invoice\Quotes::taxName($di, $quote);

        // Clientlix core patch: the quote carries its site's Terms even when opened on another host.
        $termsUrl = Site::within($di, Site::forRecord($di, 'quote', $quote['id']), static fn (): string => ($di['mod_service']('system')->getCompany()['terms_url'] ?? '') ?: $di['url']->link('tos'));

        return \Clientlix\Mod\Invoice\Quotes::forViewer($quote) + [
            'mine' => $mine,
            'invoice_url' => $invoiceHash ? $di['url']->link('invoice/' . $invoiceHash) : null,
            'terms_url' => $termsUrl,
        ];
    }

    /**
     * Clientlix: accepts a quote on its page (Quotes::answer()): a prospect gets an account and
     * the invoice is made and emailed.
     */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_accept($data): bool
    {
        $this->quoteAnswer($data, true);

        return true;
    }

    /** Clientlix: declines a quote on its page (Quotes::answer()): it becomes lost. */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_decline($data): bool
    {
        $this->quoteAnswer($data, false);

        return true;
    }

    /** Clientlix: a quote as a PDF in the reader's language (QuotePdf.php). */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_pdf($data): \Symfony\Component\HttpFoundation\Response
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('quote_ip', (string) $this->getIp());

        return \Clientlix\Mod\Invoice\QuotePdf::response($this->getDi(), \Clientlix\Mod\Invoice\Quotes::forViewer($this->quoteByHash($data)), \Locale::getDefault());
    }

    private function quoteAnswer(array $data, bool $accept): void
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('quote_ip', (string) $this->getIp());
        $quote = $this->quoteByHash($data);
        // Clientlix core patch: signed-in account users need quote access to answer their account's quotes.
        $context = \Clientlix\Mod\Client\Users::context($this->getDi());
        if ($context !== null && $quote['client_id'] === $context['client_id'] && !\Clientlix\Mod\Client\Users::allows($context, 'quotes')) {
            throw new \Clientlix\InformationException('You do not have permission to do this. Ask the account owner for access.', null, 403);
        }
        \Clientlix\Mod\Invoice\Quotes::answer($this->getDi(), (string) $data['hash'], $accept, $this->signedInClient(), (string) $this->getIp());
    }

    private function quoteByHash(array $data): array
    {
        \Clientlix\Mod\Invoice\Quotes::ensure($this->getDi());
        $quote = \Clientlix\Mod\Invoice\Quotes::findByHash($this->getDi(), (string) $data['hash']);
        // Clientlix core patch: a site that keeps its records apart opens its own quotes only (Clientlix\Site::recordScope()).
        if ($quote === null || !\Clientlix\Site::recordInScope($this->getDi(), 'quote', $quote['id'])) {
            throw new \Clientlix\InformationException('Quote not found', [], 404);
        }

        return $quote;
    }

    /** The client signed in to this session, if any (an authorized user acts for the account). */
    private function signedInClient(): ?int
    {
        $clientId = (int) ($this->getDi()['session']->get('client_id') ?? 0);

        return $clientId > 0 ? $clientId : null;
    }

    /**
     * Clientlix core patch: the limits slow the guessing of invoice links. The signed-in client's own invoices are
     * not limited (as in WHMCS): the client area opens them through these guest routes, and 10 views an hour per
     * address broke the invoice page for everyone behind that address.
     */
    private function limitUnlessOwner(string $limit, string $hash): void
    {
        $di = $this->getDi();
        if ($di['auth']->isClientLoggedIn() && (int) $di['dbal']->fetchOne('SELECT client_id FROM invoice WHERE hash = ?', [$hash]) === (int) $di['loggedin_client']->id) {
            return;
        }
        $di['rate_limiter']->consumeOrThrow($limit . '_ip', (string) $this->getIp());
        $di['rate_limiter']->consumeOrThrow($limit . '_hash', $hash);
    }
}
