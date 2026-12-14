<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #63): Razorpay, India's payment gateway for UPI, cards, net banking and wallets, in rupees.
 *
 * One payment: the client pays an invoice's balance on a Razorpay Payment Link (Razorpay's hosted page). Razorpay sends
 * the client back to ipn.php with the link's signed result, and its webhook (payment_link.paid) posts the same; either
 * way the link is read back from Razorpay, so only this site's links (reference cf<invoice>-..., note instance_id) pay
 * an invoice, each payment once.
 *
 * Automatic payments: an invoice of a renewing order can start a Razorpay Subscription. The client approves a UPI
 * Autopay mandate (or a card or bank e-mandate) on Razorpay's page; Razorpay then charges each period and its webhook
 * (subscription.charged) records the charge: the first pays the invoice, later ones pay the order's renewal invoice.
 * Cancelling here cancels it at Razorpay. UPI Autopay charges up to Rs 15,000 without the client approving each charge
 * (NPCI's limit; more needs their approval in their UPI app).
 *
 * Refunds go back through Razorpay. Follows Razorpay's API documentation (v1); not tested against a live account yet.
 */
class Payment_Adapter_Razorpay implements Clientlix\InjectionAwareInterface
{
    private const API = 'https://api.razorpay.com/v1';

    protected ?Pimple\Container $di = null;

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public function __construct(private array $config)
    {
        [$key, $secret] = $this->keys();
        if ($key === '' || $secret === '') {
            throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Razorpay', ':missing' => ($this->testMode() ? 'test' : 'live') . ' key ID and key secret'], 4001);
        }
    }

    public static function getConfig(): array
    {
        return [
            'title' => 'Razorpay',
            'supports_one_time_payments' => true,
            'supports_subscriptions' => true,
            'description' => __trans('Payments in Indian rupees (INR) on Razorpay: UPI, cards, net banking and wallets, and automatic renewals with UPI Autopay or a card. In the Razorpay dashboard, add a webhook to this portal\'s ipn.php address (shown below) with the events payment_link.paid, subscription.charged, subscription.cancelled, subscription.halted and subscription.completed.'),
            'form' => [
                'key_id' => ['text', ['label' => __trans('Live key ID:'), 'description' => __trans('Razorpay dashboard: Account and Settings, API keys. Test mode uses the test keys (rzp_test_...).'), 'required_when' => ['enabled' => true, 'test_mode' => false]]],
                'key_secret' => ['password', ['label' => __trans('Live key secret:'), 'secret' => true, 'required_when' => ['enabled' => true, 'test_mode' => false]]],
                'test_key_id' => ['text', ['label' => __trans('Test key ID:'), 'required_when' => ['enabled' => true, 'test_mode' => true]]],
                'test_key_secret' => ['password', ['label' => __trans('Test key secret:'), 'secret' => true, 'required_when' => ['enabled' => true, 'test_mode' => true]]],
                'webhook_secret' => ['password', ['label' => __trans('Webhook secret:'), 'secret' => true, 'description' => __trans('The secret you set on the webhook in the Razorpay dashboard. Without it, webhooks are refused and automatic renewals are not recorded.')]],
            ],
        ];
    }

    public function gatewayId(): int
    {
        return (int) ($this->config['gateway_id'] ?? 0);
    }

    public function testMode(): bool
    {
        return !empty($this->config['test_mode']);
    }

    /** Refunds (Invoice ServiceSubscription::gatewayCan()) always go to Razorpay. */
    public function hasApiKeys(): bool
    {
        return true;
    }

    /** On saving the gateway: Razorpay accepts the key ID and secret (a list of no payment links). */
    public function testConnection(): void
    {
        $reply = $this->call('GET', '/payment_links', ['count' => 1]);
        if (isset($reply['error'])) {
            throw new Clientlix\InformationException('Razorpay refused the key ID or key secret: :error', [':error' => $this->error($reply)]);
        }
    }

    /**
     * Sends the client to Razorpay to pay the invoice's balance once, or ($subscription) to set up automatic payments
     * for its order: a button to the Razorpay page, which opens by itself.
     */
    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $invoice_id, 'Invoice not found');
        $text = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (strtoupper((string) $invoice->currency) !== 'INR') {
            return '<p>' . $text(__trans('Razorpay takes payments in Indian rupees (INR) only.')) . '</p>';
        }
        $url = $subscription ? $this->subscriptionUrl($invoice) : $this->paymentLink($invoice);
        $json = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

        return '<p><a class="btn btn-primary" href="' . $text($url) . '">' . $text($subscription ? __trans('Set up automatic payments with Razorpay') : __trans('Pay with Razorpay')) . '</a></p>'
            . '<script nonce="' . Clientlix\Csp::nonce() . '">location.assign(' . $json . ');</script>';
    }

    /** A Payment Link for the invoice's balance: its address. Razorpay sends the client back to ipn.php with the result. */
    public function paymentLink(Model_Invoice $invoice): string
    {
        $service = $this->di['mod_service']('Invoice');
        $number = (string) $service->toApiArray($invoice)['serie_nr'];
        $reply = $this->call('POST', '/payment_links', [
            'amount' => self::paise($service->getBalanceDue($invoice)),
            'currency' => 'INR',
            'accept_partial' => false,
            // Unique per try, at most 40 characters; it names the invoice.
            'reference_id' => 'cf' . (int) $invoice->id . '-' . bin2hex(random_bytes(4)),
            'description' => mb_substr(__trans('Invoice :number', [':number' => $number]), 0, 2048),
            'customer' => $this->customer((int) $invoice->client_id),
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            'expire_by' => time() + 2 * 86400,
            // Tells this site's payments from another's on the same Razorpay account.
            'notes' => ['instance_id' => INSTANCE_ID, 'invoice_id' => (string) $invoice->id],
            'callback_url' => $this->backUrl($invoice),
            'callback_method' => 'get',
        ]);
        if (empty($reply['short_url'])) {
            throw new Clientlix\InformationException('Razorpay did not start the payment: :error', [':error' => $this->error($reply)]);
        }

        return (string) $reply['short_url'];
    }

    /**
     * A Razorpay Subscription for the invoice's order (its price and period): the address where the client approves the
     * mandate (UPI Autopay, card or e-mandate) and pays the first period.
     */
    public function subscriptionUrl(Model_Invoice $invoice): string
    {
        $period = $this->di['mod_service']('Invoice', 'Subscription')->getSubscriptionPeriod($invoice) ?? '1M';
        [$unit, $interval] = self::period($period);
        $amount = self::paise($this->di['mod_service']('Invoice')->getTotalWithTax($invoice));
        $number = (string) $this->di['mod_service']('Invoice')->toApiArray($invoice)['serie_nr'];
        $plan = $this->call('POST', '/plans', [
            'period' => $unit,
            'interval' => $interval,
            'item' => ['name' => mb_substr(__trans('Invoice :number', [':number' => $number]), 0, 80), 'amount' => $amount, 'currency' => 'INR'],
            'notes' => ['instance_id' => INSTANCE_ID],
        ]);
        if (empty($plan['id'])) {
            throw new Clientlix\InformationException('Razorpay did not start the automatic payments: :error', [':error' => $this->error($plan)]);
        }
        $reply = $this->call('POST', '/subscriptions', [
            'plan_id' => $plan['id'],
            // Razorpay needs an end: as many periods as fit in about ten years.
            'total_count' => self::count($unit, $interval),
            'customer_notify' => 1,
            'notes' => ['instance_id' => INSTANCE_ID, 'invoice_id' => (string) $invoice->id, 'gateway_id' => (string) $this->gatewayId(), 'period' => $period],
        ]);
        if (empty($reply['short_url'])) {
            throw new Clientlix\InformationException('Razorpay did not start the automatic payments: :error', [':error' => $this->error($reply)]);
        }

        return (string) $reply['short_url'];
    }

    /** Stops a subscription at Razorpay at once (cancelling it here). */
    public function cancelSubscription(string $subscriptionId): void
    {
        $reply = $this->call('POST', '/subscriptions/' . rawurlencode($subscriptionId) . '/cancel', ['cancel_at_cycle_end' => 0]);
        if (isset($reply['error']) && !str_contains(strtolower($this->error($reply)), 'cancelled')) {
            throw new Clientlix\InformationException('Razorpay did not cancel the automatic payments: :error', [':error' => $this->error($reply)]);
        }
    }

    /** Sends money of a payment (Razorpay's pay_...) back (staff refunds): Razorpay's refund ID. */
    public function refundPayment(string $transactionId, float $amount, string $currency): string
    {
        if (strtoupper($currency) !== 'INR' || preg_match('/^pay_[A-Za-z0-9]{6,32}$/', $transactionId) !== 1) {
            throw new Clientlix\InformationException('Razorpay refunds only its own payments in Indian rupees (INR).');
        }
        $reply = $this->call('POST', '/payments/' . $transactionId . '/refund', ['amount' => self::paise($amount), 'speed' => 'normal']);
        if (empty($reply['id'])) {
            throw new Clientlix\InformationException('Razorpay did not make the refund: :error', [':error' => $this->error($reply)]);
        }

        return (string) $reply['id'];
    }

    /**
     * Razorpay's return to ipn.php (a GET signed with the key secret) or its webhook (JSON signed with the webhook
     * secret). The payment is always read back from Razorpay before it is recorded.
     */
    public function processTransaction($api_admin, $id, $data, $gateway_id): void
    {
        $id = (int) $id;
        $get = array_map(static fn ($v): string => is_string($v) ? $v : '', (array) ($data['get'] ?? []));
        if (($get['razorpay_signature'] ?? '') !== '') {
            [, $secret] = $this->keys();
            $signed = ($get['razorpay_payment_link_id'] ?? '') . '|' . ($get['razorpay_payment_link_reference_id'] ?? '') . '|' . ($get['razorpay_payment_link_status'] ?? '') . '|' . ($get['razorpay_payment_id'] ?? '');
            if (!hash_equals(hash_hmac('sha256', $signed, $secret), strtolower($get['razorpay_signature']))) {
                throw new Payment_Exception('Razorpay return is not signed with this key secret');
            }
            $this->recordLink($api_admin, $id, (string) $get['razorpay_payment_link_id']);

            return;
        }

        $raw = (string) ($data['http_raw_post_data'] ?? '');
        $signature = (string) ($data['server']['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
        $webhookSecret = trim((string) ($this->config['webhook_secret'] ?? ''));
        if ($webhookSecret === '' || $signature === '' || !self::webhookSigned($raw, $signature, $webhookSecret)) {
            throw new Payment_Exception('Razorpay webhook is not signed with the webhook secret');
        }
        $event = json_decode($raw, true);
        $payload = is_array($event) ? ($event['payload'] ?? []) : [];
        switch (is_array($event) ? ($event['event'] ?? '') : '') {
            case 'payment_link.paid':
                $this->recordLink($api_admin, $id, (string) ($payload['payment_link']['entity']['id'] ?? ''));

                break;
            case 'subscription.charged':
                $this->recordCharge($api_admin, $id, (string) ($payload['subscription']['entity']['id'] ?? ''), (string) ($payload['payment']['entity']['id'] ?? ''));

                break;
            case 'subscription.cancelled':
            case 'subscription.halted':
            case 'subscription.completed':
                $this->ended($id, (string) ($payload['subscription']['entity']['id'] ?? ''), (string) $event['event']);

                break;
            default:
                $this->note($id, 'Razorpay event ' . ($event['event'] ?? '?') . ' needs nothing here.');
        }
    }

    /** Razorpay's webhook signature: HMAC-SHA256 of the raw body with the webhook secret, in hex. */
    public static function webhookSigned(string $body, string $signature, string $secret): bool
    {
        return $secret !== '' && hash_equals(hash_hmac('sha256', $body, $secret), strtolower($signature));
    }

    /** Rupees in paise, Razorpay's unit. */
    public static function paise(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * A billing period (1M, 3M, 1Y, 1W...) as Razorpay's plan period and interval. Razorpay's daily plans need an
     * interval of 7 days or more, so days are billed in weeks.
     *
     * @return array{0: string, 1: int}
     */
    public static function period(string $period): array
    {
        $count = max(1, (int) preg_replace('/\D/', '', $period));

        return match (strtoupper((string) preg_replace('/[^A-Za-z]/', '', $period))) {
            'D' => $count >= 7 ? ['daily', $count] : ['weekly', 1],
            'W' => ['weekly', $count],
            'Y' => ['yearly', $count],
            default => ['monthly', $count],
        };
    }

    /** Periods in about ten years (Razorpay's subscriptions need a count). */
    public static function count(string $unit, int $interval): int
    {
        $perYear = ['daily' => 365, 'weekly' => 52, 'monthly' => 12, 'yearly' => 1][$unit] ?? 12;

        return max(1, intdiv(10 * $perYear, max(1, $interval)));
    }

    /** A Payment Link as Razorpay reports it: its payment recorded on transaction $id and applied to its invoice once. */
    private function recordLink($api_admin, int $id, string $linkId): void
    {
        if (preg_match('/^plink_[A-Za-z0-9]{6,32}$/', $linkId) !== 1) {
            throw new Payment_Exception('Razorpay notice names no payment link');
        }
        $link = $this->call('GET', '/payment_links/' . $linkId);
        if (($link['id'] ?? '') !== $linkId || ($link['notes']['instance_id'] ?? '') !== INSTANCE_ID
            || preg_match('/^cf(\d+)-[0-9a-f]{8}$/', (string) ($link['reference_id'] ?? ''), $match) !== 1) {
            throw new Payment_Exception('Razorpay payment link :id is not for a Clientlix invoice', [':id' => $linkId]);
        }
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $match[1], 'Invoice not found');
        $payment = null;
        foreach ((array) ($link['payments'] ?? []) as $row) {
            if (is_array($row) && ($row['status'] ?? '') === 'captured') {
                $payment = $row;
            }
        }
        $row = ['invoice_id' => $invoice->id, 'type' => 'razorpay', 'currency' => 'INR', 'updated_at' => date('Y-m-d H:i:s')];
        if (($link['status'] ?? '') !== 'paid' || $payment === null || empty($payment['payment_id'])) {
            $this->di['dbal']->update('`transaction`', $row + ['txn_id' => $linkId, 'txn_status' => (string) ($link['status'] ?? 'unknown'), 'status' => Model_Transaction::STATUS_ERROR, 'error' => 'Razorpay payment not completed (' . ($link['status'] ?? 'unknown') . ')'], ['id' => $id]);

            return;
        }
        $paymentId = (string) $payment['payment_id'];
        $amount = round(((int) ($payment['amount'] ?? $link['amount_paid'] ?? 0)) / 100, 2);
        // The return and the webhook may come at once.
        Clientlix\Tools::withLock($this->di, 'cf:razorpay-payment:' . $paymentId, function () use ($api_admin, $id, $paymentId, $invoice, $amount, $row): void {
            if ($this->alreadyRecorded($id, $paymentId)) {
                return;
            }
            $service = $this->di['mod_service']('Invoice');
            $service->validatePaymentAmount($amount, $service->getBalanceDue($invoice), $invoice);
            $this->di['dbal']->update('`transaction`', $row + ['txn_id' => $paymentId, 'amount' => $amount, 'txn_status' => 'Completed'], ['id' => $id]);
            $this->credit($api_admin, (int) $invoice->client_id, $amount, $paymentId, 'Razorpay payment ' . $paymentId);
            $this->payInvoice($api_admin, $invoice);
            $this->done($id);
        });
    }

    /**
     * A subscription charge (subscription.charged): the first pays the invoice that started it (and keeps the
     * subscription here), later ones the order's renewal invoice, made now as for Stripe's renewals.
     */
    private function recordCharge($api_admin, int $id, string $subscriptionId, string $paymentId): void
    {
        if (preg_match('/^sub_[A-Za-z0-9]{6,32}$/', $subscriptionId) !== 1 || preg_match('/^pay_[A-Za-z0-9]{6,32}$/', $paymentId) !== 1) {
            throw new Payment_Exception('Razorpay notice names no subscription payment');
        }
        $subscription = $this->call('GET', '/subscriptions/' . $subscriptionId);
        $payment = $this->call('GET', '/payments/' . $paymentId);
        if (($subscription['id'] ?? '') !== $subscriptionId || ($subscription['notes']['instance_id'] ?? '') !== INSTANCE_ID || !is_numeric($subscription['notes']['invoice_id'] ?? null)) {
            throw new Payment_Exception('Razorpay subscription :id is not for a Clientlix invoice', [':id' => $subscriptionId]);
        }
        if (($payment['id'] ?? '') !== $paymentId || ($payment['status'] ?? '') !== 'captured' || strtoupper((string) ($payment['currency'] ?? '')) !== 'INR') {
            $this->di['dbal']->update('`transaction`', ['txn_id' => $paymentId, 'type' => 'razorpay', 'txn_status' => (string) ($payment['status'] ?? 'unknown'), 'status' => Model_Transaction::STATUS_ERROR, 'error' => 'Razorpay subscription payment not captured', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);

            return;
        }
        $first = $this->di['db']->getExistingModelById('Invoice', (int) $subscription['notes']['invoice_id'], 'Invoice not found');
        $amount = round(((int) $payment['amount']) / 100, 2);
        Clientlix\Tools::withLock($this->di, 'cf:razorpay-payment:' . $paymentId, function () use ($api_admin, $id, $paymentId, $subscriptionId, $subscription, $first, $amount): void {
            if ($this->alreadyRecorded($id, $paymentId)) {
                return;
            }
            $db = $this->di['dbal'];
            $db->update('`transaction`', ['txn_id' => $paymentId, 'type' => 'razorpay', 'amount' => $amount, 'currency' => 'INR', 's_id' => $subscriptionId, 'txn_status' => 'Completed', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
            $local = $this->di['db']->findOne('Subscription', 'sid = ?', [$subscriptionId]);
            if (!$local instanceof Model_Subscription) {
                try {
                    $api_admin->invoice_subscription_create([
                        'client_id' => $first->client_id, 'gateway_id' => $this->gatewayId(), 'currency' => 'INR', 'sid' => $subscriptionId, 'status' => 'active',
                        'period' => (string) ($subscription['notes']['period'] ?? '1M'), 'amount' => $amount, 'rel_type' => 'invoice', 'rel_id' => $first->id,
                    ]);
                } catch (Throwable $e) {
                    $this->di['logger']->warning('Razorpay: subscription %s was not kept: %s', $subscriptionId, $e->getMessage());
                }
            }
            $this->credit($api_admin, (int) $first->client_id, $amount, $paymentId, 'Razorpay automatic payment ' . $paymentId);
            $service = $this->di['mod_service']('Invoice');
            if ($first->status === Model_Invoice::STATUS_UNPAID) {
                $db->update('`transaction`', ['invoice_id' => $first->id], ['id' => $id]);
                $this->payInvoice($api_admin, $first);
            } else {
                try {
                    $renewal = $service->generateRenewalInvoiceForSubscriptionPayment($subscriptionId, (int) $first->client_id);
                } catch (Clientlix\SiteUnavailableException) {
                    $renewal = null;
                }
                if ($renewal instanceof Model_Invoice) {
                    $db->update('`transaction`', ['invoice_id' => $renewal->id], ['id' => $id]);
                    if (!$service->isInvoiceTypeDeposit($renewal)) {
                        $service->payInvoiceWithCredits($renewal);
                    }
                } else {
                    $api_admin->invoice_batch_pay_with_credits(['client_id' => $first->client_id]);
                }
            }
            $this->done($id);
        });
    }

    /** A subscription Razorpay stopped (cancelled, halted after failed charges, or at its end): canceled here too. */
    private function ended(int $id, string $subscriptionId, string $event): void
    {
        if ($subscriptionId !== '') {
            $this->di['dbal']->update('subscription', ['status' => 'canceled', 'updated_at' => date('Y-m-d H:i:s')], ['sid' => $subscriptionId, 'pay_gateway_id' => $this->gatewayId()]);
        }
        $this->note($id, 'Razorpay ' . $event . ' for ' . $subscriptionId . '.');
    }

    /** True (and the row closed) when the payment was applied already: the return and the webhook, "Process again". */
    private function alreadyRecorded(int $id, string $paymentId): bool
    {
        $db = $this->di['dbal'];
        $done = $db->fetchOne("SELECT id FROM `transaction` WHERE txn_id = ? AND type = 'razorpay' AND status = ? AND txn_status = ? ORDER BY id LIMIT 1", [$paymentId, Model_Transaction::STATUS_PROCESSED, 'Completed']);
        if ($done === false) {
            return false;
        }
        if ((int) $done !== $id) {
            $db->update('`transaction`', ['txn_id' => $paymentId, 'amount' => null, 'status' => Model_Transaction::STATUS_PROCESSED, 'note' => 'Payment ' . $paymentId . ' was already recorded on transaction #' . $done . '.', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        }

        return true;
    }

    /** As PayPal: the payment goes to the client's credit, which then pays the invoice (once, also on a retry). */
    private function credit($api_admin, int $clientId, float $amount, string $paymentId, string $description): void
    {
        if (!Clientlix\Mod\Client\Service::hasGatewayCredit($this->di['dbal'], 'Razorpay', $paymentId)) {
            $api_admin->client_balance_add_funds(['id' => $clientId, 'amount' => $amount, 'description' => $description, 'type' => 'Razorpay', 'rel_id' => $paymentId]);
        }
    }

    private function payInvoice($api_admin, Model_Invoice $invoice): void
    {
        $service = $this->di['mod_service']('Invoice');
        if ($service->isInvoiceTypeDeposit($invoice)) {
            $service->markAsPaid($invoice);

            return;
        }
        if (!$invoice->approved) {
            $service->approveInvoice($invoice, ['use_credits' => false]);
        }
        $api_admin->invoice_pay_with_credits(['id' => $invoice->id]);
    }

    private function done(int $id): void
    {
        $this->di['dbal']->update('`transaction`', ['status' => Model_Transaction::STATUS_PROCESSED, 'error' => null, 'error_code' => null, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
    }

    private function note(int $id, string $note): void
    {
        $this->di['dbal']->update('`transaction`', ['type' => 'razorpay', 'status' => Model_Transaction::STATUS_PROCESSED, 'note' => $note, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
    }

    /** ipn.php for this invoice, which records the result and then shows the invoice. */
    private function backUrl(Model_Invoice $invoice): string
    {
        return Clientlix\Site::current($this->di)->url . 'ipn.php?' . http_build_query(['gateway_id' => $this->gatewayId(), 'invoice_id' => (int) $invoice->id, 'invoice_hash' => $invoice->hash, 'redirect' => 1]);
    }

    /** The client as Razorpay's page fills it in. */
    private function customer(int $clientId): array
    {
        $client = $this->di['db']->getExistingModelById('Client', $clientId, 'Client not found');
        $phone = (string) preg_replace('/\D/', '', (string) $client->phone);
        $code = (string) preg_replace('/\D/', '', (string) $client->phone_cc);

        return array_filter([
            'name' => mb_substr(trim($client->first_name . ' ' . $client->last_name), 0, 100),
            'email' => (string) $client->email,
            'contact' => strlen($phone) >= 8 ? '+' . ($code ?: '91') . $phone : '',
        ], static fn (string $v): bool => $v !== '');
    }

    /** A call to Razorpay's API with the key ID and secret: its JSON reply (an "error" object when refused). */
    private function call(string $method, string $path, array $body = []): array
    {
        [$key, $secret] = $this->keys();
        $options = ['timeout' => 60, 'auth_basic' => [$key, $secret]];
        if ($method === 'GET') {
            $options['query'] = $body;
        } else {
            $options['json'] = $body === [] ? new stdClass() : $body;
        }
        try {
            return $this->di['http_client']->request($method, self::API . $path, $options)->toArray(false);
        } catch (Throwable $e) {
            throw new Payment_Exception('Razorpay did not answer: :error', [':error' => $e->getMessage()]);
        }
    }

    private function error(array $reply): string
    {
        return (string) ($reply['error']['description'] ?? $reply['error']['code'] ?? 'unknown error');
    }

    /** The key ID and secret of the current mode. */
    private function keys(): array
    {
        $prefix = $this->testMode() ? 'test_' : '';

        return [trim((string) ($this->config[$prefix . 'key_id'] ?? '')), trim((string) ($this->config[$prefix . 'key_secret'] ?? ''))];
    }
}
