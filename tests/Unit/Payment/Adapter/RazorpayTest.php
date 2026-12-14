<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #63): Razorpay (Payment_Adapter_Razorpay): Payment Links for one payment, Subscriptions for
 * automatic payments (UPI Autopay), the signed return and webhooks, payments read back before they count, refunds.
 * Razorpay's replies come from a mock HTTP client ("METHOD /path" => reply), the tables from in-memory SQLite.
 */

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function Tests\Helpers\container;

function rzpModel(string $class, array $values): object
{
    $model = new $class();
    $model->loadBean(new Tests\Helpers\DummyBean());
    foreach ($values as $key => $value) {
        $model->{$key} = $value;
    }

    return $model;
}

/** An adapter (gateway 4, test mode, keys rzp_test_K / SECRET, webhook secret WH) for invoice #5 of client #7, 1180.00 due. */
function rzpWorld(array $replies, string $currency = 'INR', string $status = 'unpaid'): object
{
    $world = new stdClass();
    $world->calls = [];
    $http = new MockHttpClient(function (string $method, string $url, array $options) use ($replies, $world): MockResponse {
        $path = substr((string) parse_url($url, PHP_URL_PATH), 3);
        $world->calls[] = [$method . ' ' . $path, json_decode((string) ($options['body'] ?? ''), true), $options['normalized_headers']['authorization'][0] ?? ''];
        $reply = $replies[$method . ' ' . $path] ?? ['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => 'Unexpected']];

        return new MockResponse((string) json_encode($reply));
    });
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, txn_status TEXT, amount TEXT, currency TEXT, type TEXT, status TEXT, error TEXT, error_code INTEGER, note TEXT, s_id TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, amount REAL)');
    $db->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY, sid TEXT, pay_gateway_id INTEGER, status TEXT, updated_at TEXT)');
    $world->db = $db;
    $world->invoice = rzpModel(Model_Invoice::class, ['id' => 5, 'client_id' => 7, 'currency' => $currency, 'hash' => 'abc', 'status' => $status, 'approved' => 1]);

    $invoices = Mockery::mock();
    $invoices->allows('getBalanceDue')->andReturn(1180.0);
    $invoices->allows('getTotalWithTax')->andReturn(1180.0);
    $invoices->allows('getSubscriptionPeriod')->andReturn('3M');
    $invoices->allows('toApiArray')->andReturn(['serie_nr' => 'CLX00005']);
    $invoices->allows('validatePaymentAmount')->andReturnUsing(fn (float $received) => $received < 1180 ? throw new Clientlix\Exception('Payment amount does not match') : null);
    $invoices->allows('isInvoiceTypeDeposit')->andReturn(false);
    $world->services = $invoices;
    $di = container();
    $di['dbal'] = $db;
    $di['http_client'] = $http;
    $di['mod_service'] = $di->protect(fn (): object => $invoices);
    $di['db'] = Mockery::mock();
    $di['db']->allows('getExistingModelById')->andReturnUsing(fn (string $type, int $id): object => $type === 'Client'
        ? rzpModel(Model_Client::class, ['id' => $id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'email' => 'asha@example.in', 'phone' => '98431 76540', 'phone_cc' => '91'])
        : $world->invoice);
    $di['db']->allows('findOne')->andReturn(null);
    $world->adapter = new Payment_Adapter_Razorpay(['gateway_id' => 4, 'test_mode' => true, 'test_key_id' => 'rzp_test_K', 'test_key_secret' => 'SECRET', 'webhook_secret' => 'WH']);
    $world->adapter->setDi($di);

    return $world;
}

function rzpLink(string $status = 'paid', array $more = []): array
{
    return $more + ['id' => 'plink_Abc123def', 'reference_id' => 'cf5-0a1b2c3d', 'status' => $status, 'amount' => 118000, 'amount_paid' => $status === 'paid' ? 118000 : 0,
        'notes' => ['instance_id' => INSTANCE_ID, 'invoice_id' => '5'],
        'payments' => $status === 'paid' ? [['payment_id' => 'pay_Xyz789uvw', 'amount' => 118000, 'status' => 'captured', 'method' => 'upi']] : []];
}

/** Razorpay's return to ipn.php, signed as its documentation says. */
function rzpReturn(string $secret = 'SECRET', string $status = 'paid'): array
{
    $get = ['razorpay_payment_id' => 'pay_Xyz789uvw', 'razorpay_payment_link_id' => 'plink_Abc123def', 'razorpay_payment_link_reference_id' => 'cf5-0a1b2c3d', 'razorpay_payment_link_status' => $status];
    $get['razorpay_signature'] = hash_hmac('sha256', 'plink_Abc123def|cf5-0a1b2c3d|' . $status . '|pay_Xyz789uvw', $secret);

    return ['source' => 'ipn', 'get' => $get + ['gateway_id' => '4', 'invoice_id' => '5']];
}

function rzpWebhook(array $event, string $secret = 'WH'): array
{
    $raw = (string) json_encode($event);

    return ['source' => 'ipn', 'http_raw_post_data' => $raw, 'server' => ['HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $raw, $secret)]];
}

test('needs the key ID and secret of the current mode, and offers automatic payments', function (): void {
    expect(fn () => new Payment_Adapter_Razorpay(['test_mode' => true, 'key_id' => 'k', 'key_secret' => 's']))->toThrow(Payment_Exception::class);
    expect(Payment_Adapter_Razorpay::getConfig())->toMatchArray(['supports_one_time_payments' => true, 'supports_subscriptions' => true]);
});

test('a payment link asks for the balance in paise, names the invoice and comes back signed to ipn.php', function (): void {
    $world = rzpWorld(['POST /payment_links' => ['id' => 'plink_Abc123def', 'short_url' => 'https://rzp.io/i/abc']]);
    $html = $world->adapter->getHtml(null, 5, false);
    [$call, $body, $auth] = $world->calls[0];

    expect($call)->toBe('POST /payment_links')
        ->and($auth)->toBe('Authorization: Basic ' . base64_encode('rzp_test_K:SECRET'))
        ->and($body)->toMatchArray(['amount' => 118000, 'currency' => 'INR', 'accept_partial' => false, 'description' => 'Invoice CLX00005', 'callback_method' => 'get'])
        ->and($body['reference_id'])->toMatch('/^cf5-[0-9a-f]{8}$/')
        ->and($body['notes'])->toBe(['instance_id' => INSTANCE_ID, 'invoice_id' => '5'])
        ->and($body['customer'])->toBe(['name' => 'Asha Rao', 'email' => 'asha@example.in', 'contact' => '+919843176540'])
        ->and($body['callback_url'])->toBe(SYSTEM_URL . 'ipn.php?gateway_id=4&invoice_id=5&invoice_hash=abc&redirect=1')
        ->and($html)->toContain('href="https://rzp.io/i/abc"');

    expect(rzpWorld([], 'USD')->adapter->getHtml(null, 5, false))->toContain('Indian rupees (INR) only');
});

test('automatic payments start a plan of the order\'s period and a subscription that names the invoice', function (): void {
    $world = rzpWorld(['POST /plans' => ['id' => 'plan_P1abcdef'], 'POST /subscriptions' => ['id' => 'sub_S1abcdef', 'short_url' => 'https://rzp.io/i/sub']]);
    expect($world->adapter->getHtml(null, 5, true))->toContain('https://rzp.io/i/sub');
    expect($world->calls[0][1])->toMatchArray(['period' => 'monthly', 'interval' => 3, 'item' => ['name' => 'Invoice CLX00005', 'amount' => 118000, 'currency' => 'INR']])
        ->and($world->calls[1][1])->toMatchArray(['plan_id' => 'plan_P1abcdef', 'total_count' => 40, 'customer_notify' => 1])
        ->and($world->calls[1][1]['notes'])->toBe(['instance_id' => INSTANCE_ID, 'invoice_id' => '5', 'gateway_id' => '4', 'period' => '3M']);
    expect(Payment_Adapter_Razorpay::period('1Y'))->toBe(['yearly', 1])
        ->and(Payment_Adapter_Razorpay::period('1W'))->toBe(['weekly', 1])
        ->and(Payment_Adapter_Razorpay::period('3D'))->toBe(['weekly', 1])
        ->and(Payment_Adapter_Razorpay::count('monthly', 1))->toBe(120);
});

test('a signed return pays the invoice once from the link read back; a forged one reads nothing', function (): void {
    $world = rzpWorld(['GET /payment_links/plink_Abc123def' => rzpLink()]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 4, 'status' => 'received']);
    $world->db->insert('`transaction`', ['id' => 41, 'gateway_id' => 4, 'status' => 'received']);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->once()->with(Mockery::subset(['id' => 7, 'amount' => 1180.0, 'type' => 'Razorpay', 'rel_id' => 'pay_Xyz789uvw']));
    $api->shouldReceive('invoice_pay_with_credits')->once()->with(['id' => 5]);

    $world->adapter->processTransaction($api, 40, rzpReturn(), 4);
    expect($world->db->fetchAssociative('SELECT txn_id, txn_status, amount, status FROM `transaction` WHERE id = 40'))->toBe(['txn_id' => 'pay_Xyz789uvw', 'txn_status' => 'Completed', 'amount' => '1180', 'status' => 'processed']);

    // The webhook of the same payment.
    $world->adapter->processTransaction($api, 41, rzpWebhook(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_Abc123def']]]]), 4);
    expect($world->db->fetchOne('SELECT note FROM `transaction` WHERE id = 41'))->toBe('Payment pay_Xyz789uvw was already recorded on transaction #40.');

    $forged = rzpWorld(['GET /payment_links/plink_Abc123def' => rzpLink()]);
    expect(fn () => $forged->adapter->processTransaction(Mockery::mock(), 40, rzpReturn('OTHER'), 4))->toThrow(Payment_Exception::class, 'not signed')
        ->and($forged->calls)->toBe([]);
    expect(fn () => $forged->adapter->processTransaction(Mockery::mock(), 40, rzpWebhook(['event' => 'payment_link.paid'], 'OTHER'), 4))->toThrow(Payment_Exception::class, 'not signed');
});

test('a link of another site, or one not paid, pays nothing', function (array $link, ?string $error): void {
    $world = rzpWorld(['GET /payment_links/plink_Abc123def' => $link]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 4, 'status' => 'received']);
    $run = fn () => $world->adapter->processTransaction(Mockery::mock(), 40, rzpReturn(), 4);
    $error === null ? $run() : expect($run)->toThrow(Payment_Exception::class, $error);
    expect($world->db->fetchOne('SELECT status FROM `transaction` WHERE id = 40'))->toBe($error === null ? 'error' : 'received');
})->with([
    'another site' => [rzpLink('paid', ['notes' => ['instance_id' => 'other']]), 'is not for a Clientlix invoice'],
    'another shop\'s reference' => [rzpLink('paid', ['reference_id' => 'ORDER-1']), 'is not for a Clientlix invoice'],
    'not paid' => [rzpLink('created'), null],
]);

test('subscription charges pay the first invoice, then renewal invoices; a stopped one is cancelled here', function (): void {
    $sub = ['id' => 'sub_S1abcdef', 'notes' => ['instance_id' => INSTANCE_ID, 'invoice_id' => '5', 'period' => '1M']];
    $world = rzpWorld(['GET /subscriptions/sub_S1abcdef' => $sub, 'GET /payments/pay_First0001' => ['id' => 'pay_First0001', 'status' => 'captured', 'currency' => 'INR', 'amount' => 118000]]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 4, 'status' => 'received']);
    $api = Mockery::mock();
    $api->shouldReceive('invoice_subscription_create')->once()->with(Mockery::subset(['sid' => 'sub_S1abcdef', 'gateway_id' => 4, 'period' => '1M', 'rel_id' => 5]));
    $api->shouldReceive('client_balance_add_funds')->once();
    $api->shouldReceive('invoice_pay_with_credits')->once()->with(['id' => 5]);
    $charged = fn (string $payment): array => rzpWebhook(['event' => 'subscription.charged', 'payload' => ['subscription' => ['entity' => ['id' => 'sub_S1abcdef']], 'payment' => ['entity' => ['id' => $payment]]]]);
    $world->adapter->processTransaction($api, 40, $charged('pay_First0001'), 4);
    expect($world->db->fetchAssociative('SELECT invoice_id, s_id, status FROM `transaction` WHERE id = 40'))->toBe(['invoice_id' => 5, 's_id' => 'sub_S1abcdef', 'status' => 'processed']);

    // A later month: the first invoice is paid, so the renewal invoice is made and paid with the credit.
    $later = rzpWorld(['GET /subscriptions/sub_S1abcdef' => $sub, 'GET /payments/pay_Second002' => ['id' => 'pay_Second002', 'status' => 'captured', 'currency' => 'INR', 'amount' => 118000]], 'INR', 'paid');
    $renewal = rzpModel(Model_Invoice::class, ['id' => 9, 'client_id' => 7, 'currency' => 'INR', 'status' => 'unpaid']);
    $later->services->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')->once()->with('sub_S1abcdef', 7)->andReturn($renewal);
    $later->services->shouldReceive('payInvoiceWithCredits')->once()->with($renewal);
    $later->db->insert('`transaction`', ['id' => 41, 'gateway_id' => 4, 'status' => 'received']);
    $api2 = Mockery::mock();
    $api2->shouldReceive('invoice_subscription_create')->once();
    $api2->shouldReceive('client_balance_add_funds')->once()->with(Mockery::subset(['rel_id' => 'pay_Second002']));
    $later->adapter->processTransaction($api2, 41, $charged('pay_Second002'), 4);
    expect($later->db->fetchOne('SELECT invoice_id FROM `transaction` WHERE id = 41'))->toBe(9);

    $later->db->insert('subscription', ['id' => 1, 'sid' => 'sub_S1abcdef', 'pay_gateway_id' => 4, 'status' => 'active']);
    $later->db->insert('`transaction`', ['id' => 42, 'gateway_id' => 4, 'status' => 'received']);
    $later->adapter->processTransaction(Mockery::mock(), 42, rzpWebhook(['event' => 'subscription.halted', 'payload' => ['subscription' => ['entity' => ['id' => 'sub_S1abcdef']]]]), 4);
    expect($later->db->fetchOne('SELECT status FROM subscription WHERE id = 1'))->toBe('canceled');
});

test('refunds a payment in paise; only its own rupee payments', function (): void {
    $world = rzpWorld(['POST /payments/pay_Xyz789uvw/refund' => ['id' => 'rfnd_R1abcdef', 'amount' => 52500]]);
    expect($world->adapter->refundPayment('pay_Xyz789uvw', 525, 'INR'))->toBe('rfnd_R1abcdef')
        ->and($world->calls[0][1])->toBe(['amount' => 52500, 'speed' => 'normal']);
    expect(fn () => $world->adapter->refundPayment('pay_Xyz789uvw', 5, 'USD'))->toThrow(Clientlix\InformationException::class);
});
