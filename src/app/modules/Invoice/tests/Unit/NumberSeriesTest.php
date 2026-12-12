<?php

declare(strict_types=1);

/**
 * Clientlix: invoices, paid invoices, refund invoices and credit notes of a site with its own number series
 * (Clientlix\NumberSeries), on an in-memory SQLite copy of the rows the numbering reads; the invoices are saved
 * through a stand-in of the database service that writes their number there.
 */

use Clientlix\Mod\Currency\Repository\CurrencyRepository;
use Clientlix\Mod\Invoice\Service;
use Clientlix\NumberSeries;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;
use function Tests\Helpers\moduleService;

/** Invoice 1 on site B (module "shop") numbered B-7 and unpaid (its counter is at 8), and `$rows` more (id => site key). */
function seriesInvoiceDb(array $rows = []): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, serie TEXT, nr TEXT, status TEXT, currency TEXT)');
    $db->executeStatement('CREATE TABLE invoice_number_counter (prefix TEXT PRIMARY KEY, next_nr INTEGER NOT NULL, updated_at TEXT NOT NULL)');
    $db->insert('client', ['id' => 5]);
    $db->insert('invoice', ['id' => 1, 'client_id' => 5, 'site' => 'shop/b', 'serie' => 'B-', 'nr' => '7', 'status' => 'unpaid', 'currency' => 'USD']);
    $db->insert('invoice_number_counter', ['prefix' => 'B-', 'next_nr' => 8, 'updated_at' => '2026-11-28 10:00:00']);
    foreach ($rows as $id => $site) {
        $db->insert('invoice', ['id' => $id, 'client_id' => 5, 'site' => $site, 'status' => 'unpaid', 'currency' => 'USD']);
    }

    return $db;
}

/**
 * The invoice service on `$db`: the site module "shop" (switched on unless `$module` is false) answers numberSeries()
 * with `$answer` (or throws it); `$services` replace the stand-ins of other modules. `$db` keeps every invoice saved.
 */
function seriesInvoiceService(Connection $db, mixed $answer, bool $module = true, array $services = [], array $settings = []): Service
{
    $di = container();
    $di['dbal'] = $db;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $shop = new class($answer) {
        public function __construct(private readonly mixed $answer)
        {
        }

        public function siteByKey(string $key): Clientlix\Site
        {
            return new Clientlix\Site('https://b.example.test/', 'b.example.test', $key);
        }

        public function numberSeries(string $key): ?NumberSeries
        {
            if ($this->answer instanceof Throwable) {
                throw $this->answer;
            }

            return $this->answer;
        }
    };
    $extension = Mockery::mock();
    $extension->shouldReceive('getCoreAndActiveModules')->andReturn($module ? ['shop'] : []);
    $system = Mockery::mock(Clientlix\Mod\System\Service::class);
    $system->shouldReceive('getParamValue')->andReturnUsing(fn (string $param, mixed $default = null): mixed => ($settings + ['invoice_series' => 'CF', 'invoice_series_paid' => 'CF-PAID', 'invoice_cn_series' => 'CN-'])[$param] ?? $default);
    $system->shouldNotReceive('reserveNextNumericParamValue', 'setParamValue');
    $repository = Mockery::mock(CurrencyRepository::class);
    $repository->shouldReceive('getRateByCode')->andReturn(1.0);
    $currency = Mockery::mock();
    $currency->shouldReceive('getCurrencyRepository')->andReturn($repository);
    $di['mod_service'] = $di->protect(moduleService($services + ['extension' => $extension, 'shop' => $shop, 'system' => $system, 'currency' => $currency]));
    $di['mod'] = $di->protect(function (string $name): object {
        $mod = Mockery::mock(Clientlix\Module::class);
        $mod->shouldReceive('hasManifest')->andReturn(true);
        $mod->shouldReceive('getManifest')->andReturn(['id' => $name, 'sites' => true]);
        $mod->shouldReceive('cannotRun')->andReturn(null);
        $mod->shouldReceive('getConfig')->andReturn([]);

        return $mod;
    });
    $store = Mockery::mock(Clientlix\Database::class);
    $store->shouldReceive('find')->andReturn([]);
    $store->shouldReceive('getAll')->andReturn([]);
    $store->shouldReceive('transaction')->andReturnUsing(fn (callable $work): mixed => $db->transactional(fn (): mixed => $work()));
    $store->shouldReceive('store')->andReturnUsing(function (object $model) use ($db): int {
        if ($model instanceof Model_Invoice) {
            $db->update('invoice', ['serie' => $model->serie, 'nr' => $model->nr, 'status' => $model->status], ['id' => $model->id]);
        }

        return (int) $model->id;
    });
    $di['db'] = $store;

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('countIncome', 'addNote');
    $service->shouldReceive('getTotalWithTax')->andReturn(10.0);
    $service->shouldReceive('toApiArray')->andReturn([]);
    $service->setDi($di);

    return $service;
}

function seriesInvoice(int $id): Model_Invoice
{
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $invoice->id = $id;
    $invoice->client_id = 5;
    $invoice->status = Model_Invoice::STATUS_UNPAID;

    return $invoice;
}

/** Site B's series; `$paidNext` null: a paid invoice keeps its invoice number (the paid prefix is then the invoice prefix). */
function siteBInvoiceSeries(?int $paidNext = 100): NumberSeries
{
    return new NumberSeries(invoice: 'B-', invoiceNext: 7, paid: $paidNext === null ? 'B-' : 'BP-', paidNext: $paidNext, creditNote: 'BCN-', creditNoteNext: 1, quote: 'BQ-', quoteNext: 1);
}

/** @return array{0: string, 1: string, 2: string} serie, nr and status of an invoice */
function seriesRow(Connection $db, int $id): array
{
    return array_values(array_map('strval', $db->fetchAssociative('SELECT serie, nr, status FROM invoice WHERE id = ?', [$id])));
}

test('a new invoice of a site with its own series takes the series\' next number when it is saved; the primary site keeps the core\'s counter', function (): void {
    $db = seriesInvoiceDb([2 => 'shop/b', 3 => 'shop/b', 4 => null]);
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 5;
    $clientService = Mockery::mock(Clientlix\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')->andReturn([]);
    $tax = Mockery::mock(Clientlix\Mod\Invoice\ServiceTax::class);
    $tax->shouldReceive('getTaxRateForClient')->andReturn(0);
    $service = seriesInvoiceService($db, siteBInvoiceSeries(), true, ['client' => $clientService, 'invoice:tax' => $tax]);
    $di = $service->getDi();
    $di['db']->shouldReceive('load')->andReturn($client);
    $di['mod_service']('system')->shouldReceive('getCompany')->andReturn([]);
    // The primary site's invoice: the core's counter, as before.
    $service->shouldReceive('getNextInvoiceNumber')->once()->andReturn(41);

    foreach ([2, 3, 4] as $id) {
        $service->setInvoiceDefaults(seriesInvoice($id));
    }

    expect([seriesRow($db, 2), seriesRow($db, 3), seriesRow($db, 4)])->toBe([['B-', '8', 'unpaid'], ['B-', '9', 'unpaid'], ['CF', '41', 'unpaid']])
        ->and((int) $db->fetchOne("SELECT next_nr FROM invoice_number_counter WHERE prefix = 'B-'"))->toBe(10);
});

test('an invoice of a site with its own series takes its next paid number once: a second payment notice numbers nothing', function (): void {
    $db = seriesInvoiceDb();
    $service = seriesInvoiceService($db, siteBInvoiceSeries());

    expect($service->markAsPaid(seriesInvoice(1), false, false, true))->toBeTrue()
        ->and($service->markAsPaid(seriesInvoice(1), false, false, true))->toBeTrue()
        ->and(seriesRow($db, 1))->toBe(['BP-', '100', 'paid'])
        ->and((int) $db->fetchOne("SELECT next_nr FROM invoice_number_counter WHERE prefix = 'BP-'"))->toBe(101);
});

test('without a next paid number, a paid invoice keeps its invoice number', function (): void {
    $db = seriesInvoiceDb();

    expect(seriesInvoiceService($db, siteBInvoiceSeries(null))->markAsPaid(seriesInvoice(1), false, false, true))->toBeTrue()
        ->and(seriesRow($db, 1))->toBe(['B-', '7', 'paid'])
        ->and($db->fetchAllKeyValue('SELECT prefix, next_nr FROM invoice_number_counter'))->toBe(['B-' => 8]);
});

test('without a next paid number, an invoice numbered before the site had its series keeps its prefix too', function (): void {
    $db = seriesInvoiceDb();
    // Invoice 2 of site B, numbered CF7 by the core's counter before the site's series was turned on (B-7 is invoice 1).
    $db->insert('invoice', ['id' => 2, 'client_id' => 5, 'site' => 'shop/b', 'serie' => 'CF', 'nr' => '7', 'status' => 'unpaid', 'currency' => 'USD']);

    expect(seriesInvoiceService($db, siteBInvoiceSeries(null))->markAsPaid(seriesInvoice(2), false, false, true))->toBeTrue()
        ->and(seriesRow($db, 2))->toBe(['CF', '7', 'paid'])
        ->and($db->fetchAllKeyValue('SELECT prefix, next_nr FROM invoice_number_counter'))->toBe(['B-' => 8]);
});

test('a payment is never refused for its number: a failing site module, or a site invoice paid while its module is off, keeps it', function (): void {
    $failing = seriesInvoiceDb();
    $off = seriesInvoiceDb([2 => null]);
    $failingService = seriesInvoiceService($failing, new RuntimeException('settings unreadable'));
    $offService = seriesInvoiceService($off, null, false);

    expect($failingService->markAsPaid(seriesInvoice(1), false, false, true))->toBeTrue()
        ->and(seriesRow($failing, 1))->toBe(['B-', '7', 'paid'])
        ->and(array_column($failingService->getDi()['logger']->calls, 'params', 'method')['warning'] ?? null)->toBe(['Invoice #%s keeps its number when paid: %s', 1, 'settings unreadable'])
        ->and($offService->markAsPaid(seriesInvoice(1), false, false, true))->toBeTrue()
        ->and(seriesRow($off, 1))->toBe(['B-', '7', 'paid'])
        // Without a site module, an invoice of the primary site takes the core's paid prefix as before.
        ->and($offService->markAsPaid(seriesInvoice(2), false, false, true))->toBeTrue()
        ->and(seriesRow($off, 2)[0])->toBe('CF-PAID');
});

test('an invoice whose number cannot be taken is not left behind, approved or as an empty draft', function (Closure $make): void {
    $db = seriesInvoiceDb();
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 5;
    $client->currency = 'USD';
    $clientService = Mockery::mock(Clientlix\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')->andReturn([]);
    $items = Mockery::mock();
    $items->shouldNotReceive('generateForAddFunds');
    $service = seriesInvoiceService($db, new RuntimeException('settings unreadable'), true, ['client' => $clientService, 'invoice:invoiceitem' => $items]);
    $di = $service->getDi();
    $di['mod_service']('system')->shouldReceive('getCompany')->andReturn([]);
    $proforma = new Model_Invoice();
    $proforma->loadBean(new Tests\Helpers\DummyBean());
    // A new invoice of the client on site B (Add funds approves it at once: auto-approval is on by default).
    $store = Mockery::mock(Clientlix\Database::class);
    $store->shouldReceive('dispense')->with('Invoice')->andReturn($proforma);
    $store->shouldReceive('load')->andReturn($client);
    $store->shouldReceive('transaction')->andReturnUsing(fn (callable $work): mixed => $db->transactional(fn (): mixed => $work()));
    $store->shouldReceive('store')->andReturnUsing(function (Model_Invoice $model) use ($db): int {
        $db->insert('invoice', ['client_id' => 5, 'site' => 'shop/b', 'status' => $model->status, 'currency' => 'USD']);

        return $model->id = (int) $db->lastInsertId();
    });
    $di['db'] = $store;

    expect(fn () => $make($service, $client))->toThrow(RuntimeException::class, 'settings unreadable')
        ->and((int) $db->fetchOne('SELECT COUNT(*) FROM invoice'))->toBe(1)
        ->and($di['events_manager']->events)->toBe([]);
})->with([
    'Add funds (approved at once)' => [fn (Service $service, Model_Client $client): mixed => $service->generateFundsInvoice($client, 20)],
    'a new invoice (staff, checkout, a quote)' => [fn (Service $service, Model_Client $client): mixed => $service->prepareInvoice($client, [])],
]);

test('a refund invoice numbered by the core counter takes the core prefix, not the site prefix of its source', function (): void {
    $db = seriesInvoiceDb([91 => 'shop/b']);
    $db->update('invoice', ['status' => 'paid'], ['id' => 1]);
    $source = seriesInvoice(1);
    $source->status = Model_Invoice::STATUS_PAID;
    $source->serie = 'B-';
    $refund = seriesInvoice(91);
    $line = new Model_InvoiceItem();
    $line->loadBean(new Tests\Helpers\DummyBean());
    // The site module is switched off and the core paid prefix is blank.
    $service = seriesInvoiceService($db, null, false, [], ['invoice_refund_logic' => 'negative_invoice', 'invoice_series_paid' => '']);
    $store = $service->getDi()['db'];
    $store->shouldReceive('dispense')->with('Invoice')->andReturn($refund);
    $store->shouldReceive('dispense')->with('InvoiceItem')->andReturn($line);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
    $service->shouldReceive('getNextInvoiceNumber')->andReturn(7);

    (new ReflectionMethod(Service::class, 'refundInvoiceLocked'))->invoke($service, $source, null);

    expect(seriesRow($db, 91)[0])->toBe('CF');
});

test('a credit note and a refund invoice of a site with its own series are numbered in it', function (): void {
    $db = seriesInvoiceDb([90 => 'shop/b', 91 => 'shop/b']);
    $db->update('invoice', ['status' => 'paid'], ['id' => 1]);
    $source = seriesInvoice(1);
    $source->status = Model_Invoice::STATUS_PAID;
    $creditNote = seriesInvoice(90);
    $refund = seriesInvoice(91);
    $line = new Model_InvoiceItem();
    $line->loadBean(new Tests\Helpers\DummyBean());
    $service = seriesInvoiceService($db, siteBInvoiceSeries(null), true, [], ['invoice_refund_logic' => 'negative_invoice']);
    $store = $service->getDi()['db'];
    $store->shouldReceive('getExistingModelById')->andReturn($source);
    $store->shouldReceive('dispense')->with('Invoice')->andReturn($creditNote, $refund);
    $store->shouldReceive('dispense')->with('InvoiceItem')->andReturn($line);
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);

    $service->creditNote(1, 'Credit for the unused time of order #2 (downgrade)', 5.0, false, 'Downgrade.', 2);
    // A refund invoice of a series without a next paid number: the next invoice number.
    $refunded = (new ReflectionMethod(Service::class, 'refundInvoiceLocked'))->invoke($service, $source, null);

    expect(seriesRow($db, 90))->toBe(['BCN-', '1', 'refunded'])
        ->and($refunded)->toBe(91)
        ->and(seriesRow($db, 91))->toBe(['B-', '8', 'refunded']);
});
