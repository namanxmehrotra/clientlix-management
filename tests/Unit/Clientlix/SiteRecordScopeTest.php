<?php

declare(strict_types=1);

/**
 * Clientlix: a site that keeps its records apart (Clientlix\Site::recordScope(), the site module's strictRecords()):
 * a client signed in there sees and acts on that site's orders, invoices, statement, quotes and tickets only; a record
 * without a site follows its client unless primary keeps records apart. Without a site module, or a module that does not ask for it, nothing changes.
 */

use Clientlix\Mod\Invoice\MassPay;
use Clientlix\Site;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;
use function Tests\Helpers\model;

/**
 * $di with the site module "shop" switched on and the request on `$request` (null: the primary site). `$strict` is the
 * module's strictRecords() answer: a Throwable it throws, or null for a module without that answer. `$services`
 * answers the other modules.
 */
function scopeSites(Pimple\Container $di, ?Site $request, mixed $strict, array $services = [], ?bool $primaryStrict = null): void
{
    $shop = $strict === null ? new class {
    } : new class($strict, $primaryStrict) {
        public function __construct(private readonly mixed $strict, private readonly ?bool $primaryStrict)
        {
        }

        public function siteByKey(string $key): ?Site
        {
            return in_array($key, ['b', 'c'], true) ? new Site("https://{$key}.example.test/", "{$key}.example.test", $key) : null;
        }

        public function strictRecords(Site $site): bool
        {
            if ($this->strict instanceof Throwable) {
                throw $this->strict;
            }

            return $site->key === null ? ($this->primaryStrict ?? $this->strict) : $this->strict;
        }
    };
    $extension = Mockery::mock();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $extension->allows('isExtensionActive')->andReturn(true);
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => match (strtolower($module)) {
        'extension' => $extension,
        'shop' => $shop,
        default => $services[strtolower($module . ($sub === '' ? '' : ':' . $sub))] ?? Mockery::mock()->shouldIgnoreMissing(),
    });
    $mod = Mockery::mock(Clientlix\Module::class);
    $mod->allows('hasManifest')->andReturn(true);
    $mod->allows('getManifest')->andReturn(['sites' => true]);
    $mod->allows('cannotRun')->andReturn(null);
    $mod->allows('getService')->andReturn($extension);
    $mod->allows('hasService')->andReturn(false);
    $di['mod'] = $di->protect(fn (): object => $mod);
    if ($request !== null) {
        $di['site'] = $request;
    }
}

function scopeSiteB(): Site
{
    return new Site('https://b.example.test/', 'b.example.test', 'shop/b');
}

/** Client #7 (on site B) has a record of each kind on B (#1), one without a site (#2: the primary site's) and one on site C (#3). */
function scopeDb(): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)',
        "CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, group_master INTEGER DEFAULT 1, status TEXT DEFAULT 'active', updated_at TEXT)",
        "CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, approved INTEGER DEFAULT 1, status TEXT DEFAULT 'unpaid', serie TEXT, nr TEXT, currency TEXT, created_at TEXT, updated_at TEXT)",
        'CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id INTEGER, title TEXT, task TEXT, status TEXT, quantity INTEGER, price REAL, charged INTEGER, taxed INTEGER, created_at TEXT, updated_at TEXT)',
        "CREATE TABLE support_ticket (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, status TEXT DEFAULT 'open', updated_at TEXT)",
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('client', ['id' => 7, 'site' => 'shop/b']);
    foreach (['client_order', 'invoice', 'support_ticket'] as $table) {
        foreach ([1 => 'shop/b', 2 => null, 3 => 'shop/c'] as $id => $site) {
            $db->insert($table, ['id' => $id, 'client_id' => 7, 'site' => $site] + ($table === 'invoice' ? [] : ['updated_at' => "2026-01-0{$id}"]));
        }
    }

    return $db;
}

function scopeClient(): Model_Client
{
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $client->id = 7;

    return $client;
}

test('without a site module, or one that does not keep records apart, nothing is limited and nothing is asked', function (): void {
    $di = container();
    // Any query fails the test.
    $di['dbal'] = Mockery::mock(Connection::class);
    $extension = Mockery::mock();
    $extension->allows('getCoreAndActiveModules')->andReturn([]);
    $di['mod_service'] = $di->protect(fn (): object => $extension);
    $answers = [[Site::recordScope($di), Site::inScope($di, 'shop/c'), Site::recordInScope($di, 'order', 3), Site::scopeSql($di, 'co.site', 'co.client_id', 'site_scope')]];
    foreach ([false, null] as $strict) {
        $di = container();
        $di['dbal'] = Mockery::mock(Connection::class);
        scopeSites($di, scopeSiteB(), $strict);
        $answers[] = [Site::recordScope($di), Site::inScope($di, 'shop/c'), Site::recordInScope($di, 'order', 3), Site::scopeSql($di, 'co.site', 'co.client_id', 'site_scope')];
    }

    expect($answers)->toBe(array_fill(0, 3, [null, true, true, null]));
});

test('a site that keeps its records apart has its own records only, and the primary site those without a site', function (): void {
    $di = container();
    $di['dbal'] = scopeDb();
    scopeSites($di, scopeSiteB(), true);
    $siteB = [Site::recordScope($di), Site::inScope($di, 'shop/b'), Site::inScope($di, null), Site::recordInScope($di, 'order', 1), Site::recordInScope($di, 'order', 2),
        Site::recordInScope($di, 'invoice', 3), Site::scopeSql($di, 'co.site', 'co.client_id', 'site_scope'), Site::scopeSql($di, 'i.site', 'i.client_id')];
    $di = container();
    $di['dbal'] = scopeDb();
    scopeSites($di, null, true);
    $primary = [Site::recordScope($di), Site::inScope($di, null), Site::inScope($di, 'shop/b'), Site::recordInScope($di, 'ticket', 2), Site::recordInScope($di, 'ticket', 1)];

    expect($siteB)->toBe(['shop/b', true, false, true, false, false, ["COALESCE(co.site, '') = :site_scope", ['site_scope' => 'shop/b']], ["COALESCE(i.site, '') = ?", ['shop/b']]])
        ->and($primary)->toBe(['', true, false, true, false]);
});

test('legacy invoices and orders follow their client unless primary keeps records apart', function (): void {
    $db = scopeDb();
    foreach ([[scopeSiteB(), false, [1, 2]], [null, true, [2]]] as [$site, $primaryStrict, $expected]) {
        $di = container();
        $di['dbal'] = $db;
        scopeSites($di, $site, true, primaryStrict: $primaryStrict);
        foreach (['invoice' => 'invoice', 'order' => 'client_order'] as $type => $table) {
            [$where, $params] = Site::scopeSql($di, 'r.site', 'r.client_id');
            $listed = $db->fetchFirstColumn("SELECT r.id FROM {$table} r WHERE r.client_id = 7 AND {$where} ORDER BY r.id", $params);

            expect(array_map('intval', $listed))->toBe($expected)
                ->and(Site::recordInScope($di, $type, 2))->toBeTrue()
                ->and(Site::recordInScope($di, $type, 3))->toBeFalse();
        }
    }
});

test('a site module that cannot answer keeps the client area to the site\'s own records', function (): void {
    $di = container();
    scopeSites($di, scopeSiteB(), new RuntimeException('the settings could not be read'));

    expect(Site::recordScope($di))->toBe('shop/b')
        ->and(array_column($di['logger']->calls, 'params'))->toContain(['The records of b.example.test are kept to that site: the settings could not be read', []]);
});

test('a client call that names another site\'s service or ticket is not found; its own site\'s goes on', function (): void {
    $di = container();
    $di['dbal'] = scopeDb();
    // A call past the gate reads this database too (and may fail on it), never a connection stand-in.
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing()->allows('getConnection')->andReturn($di['dbal'])->getMock();
    scopeSites($di, scopeSiteB(), true);
    $dispatcher = new Clientlix\Api\Dispatcher();
    $dispatcher->setDi($di);
    $gate = static function (string $call, array $data) use ($dispatcher): string {
        try {
            $dispatcher->dispatch(scopeClient(), $call, $data);
        } catch (Throwable $e) {
            // The gate answers 404; the call itself may fail later with the same text on this test database.
            if ($e->getCode() === 404 && in_array($e->getMessage(), ['Order not found', 'Ticket not found'], true)) {
                return $e->getMessage() . ' ' . $e->getCode();
            }
        }

        // Past the gate (the call itself may fail on this test database).
        return 'served';
    };

    expect([$gate('servicehosting_change_password', ['order_id' => 3]), $gate('servicehosting_change_password', ['order_id' => 2]), $gate('servicehosting_change_password', ['order_id' => 1]),
        $gate('support_ticket_secret_list', ['ticket_id' => 3]), $gate('support_ticket_secret_list', ['ticket_id' => 1])])
        ->toBe(['Order not found 404', 'Order not found 404', 'served', 'Ticket not found 404', 'served']);
});

test('the client area lists and opens that site\'s orders only; staff still see every order', function (): void {
    $di = container();
    $db = scopeDb();
    $di['dbal'] = $db;
    scopeSites($di, scopeSiteB(), true);
    $service = new Clientlix\Mod\Order\Service();
    $service->setDi($di);
    $order = new Model_ClientOrder();
    $order->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->allows('findOne')->andReturn($order);
    $list = static fn (bool $clientArea): array => array_map('intval', $db->fetchFirstColumn(...$service->getSearchQuery(['client_id' => 7], $clientArea)));

    expect($list(true))->toBe([1])
        ->and($list(false))->toBe([3, 2, 1])
        ->and($service->findForClientById(scopeClient(), 3))->toBeNull()
        ->and($service->findForClientById(scopeClient(), 1))->toBe($order);
});

test('the client area lists and opens that site\'s invoices only; staff still see every invoice', function (): void {
    $di = container();
    $db = scopeDb();
    $di['dbal'] = $db;
    $invoices = new Clientlix\Mod\Invoice\Service();
    $invoices->setDi($di);
    scopeSites($di, scopeSiteB(), true, ['invoice' => $invoices]);
    $list = static function (bool $clientArea) use ($db, $invoices): array {
        [$sql, $params] = $invoices->getSearchQuery(['client_id' => 7, 'approved' => 1], $clientArea);

        return array_map('intval', $db->fetchFirstColumn($sql, $params));
    };
    $api = new Clientlix\Mod\Invoice\Api\Client();
    $api->setDi($di);
    $api->setIdentity(scopeClient());
    $api->setService(Mockery::mock(Clientlix\Mod\Invoice\Service::class)->allows('toApiArray')->andReturn(['id' => 1])->getMock());
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    $di['db']->allows('findOne')->andReturn($invoice);
    $open = static function (int $id) use ($invoice, $api): string {
        $invoice->id = $id;
        try {
            return json_encode($api->get(['hash' => 'abc']));
        } catch (Clientlix\InformationException $e) {
            return $e->getMessage();
        }
    };

    expect($list(true))->toBe([1])
        ->and($list(false))->toBe([3, 2, 1])
        ->and($open(1))->toBe('{"id":1}')
        ->and($open(3))->toBe('Invoice was not found')
        ->and($open(2))->toBe('Invoice was not found');
});

test('the client area statement has that site\'s invoices and their payments only; staff see the whole account', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE currency (code TEXT PRIMARY KEY, is_default INTEGER)',
        'CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT)',
        'CREATE TABLE client (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, company TEXT, email TEXT, currency TEXT, lang TEXT)',
        'CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, serie TEXT, nr TEXT, currency TEXT, status TEXT, approved INTEGER, gateway_id INTEGER, taxrate TEXT, tax_adjust REAL DEFAULT 0, paid_at TEXT, created_at TEXT)',
        'CREATE TABLE invoice_item (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INTEGER, type TEXT, task TEXT, price REAL, quantity INTEGER, taxed INTEGER)',
        'CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER)',
        'CREATE TABLE client_balance (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, type TEXT, rel_id INTEGER, amount REAL, description TEXT, created_at TEXT)',
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('currency', ['code' => 'USD', 'is_default' => 1]);
    $db->insert('client', ['id' => 7, 'first_name' => 'Ada', 'last_name' => 'Lee', 'company' => '', 'email' => 'ada@example.com', 'currency' => 'USD']);
    // Invoice #1 (site B, 100) and #2 (no site, 50), each paid through the balance; then 10 of credit given by staff.
    foreach ([1 => ['shop/b', 100.0], 2 => [null, 50.0]] as $id => [$site, $price]) {
        $db->insert('invoice', ['id' => $id, 'client_id' => 7, 'site' => $site, 'serie' => 'CF-', 'nr' => (string) $id, 'currency' => 'USD', 'status' => 'paid', 'approved' => 1, 'taxrate' => '0', 'paid_at' => "2026-0{$id}-02 10:00:00", 'created_at' => "2026-0{$id}-01 10:00:00"]);
        $db->insert('invoice_item', ['invoice_id' => $id, 'price' => $price, 'quantity' => 1, 'taxed' => 0]);
        $db->insert('"transaction"', ['id' => $id, 'invoice_id' => $id]);
        $db->insert('client_balance', ['client_id' => 7, 'type' => 'transaction', 'rel_id' => $id, 'amount' => $price, 'description' => '', 'created_at' => "2026-0{$id}-02 10:00:00"]);
        $db->insert('client_balance', ['client_id' => 7, 'type' => 'invoice', 'rel_id' => $id, 'amount' => -$price, 'description' => '', 'created_at' => "2026-0{$id}-02 10:00:00"]);
    }
    $db->insert('client_balance', ['client_id' => 7, 'type' => 'gift', 'rel_id' => null, 'amount' => 10, 'description' => 'Goodwill', 'created_at' => '2026-03-01 10:00:00']);
    $di = container();
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->allows('getConnection')->andReturn($db)->getMock();
    scopeSites($di, scopeSiteB(), true);
    $lines = static fn (array $statement): array => array_map(static fn (array $l): string => $l['type'] . ' ' . ($l['invoice_id'] ?? '-') . ' ' . ($l['debit'] - $l['credit']), $statement['lines']);
    $client = Clientlix\Mod\Invoice\Statement::build($di, 7, '', '', true);
    $staff = Clientlix\Mod\Invoice\Statement::build($di, 7);

    expect($lines($client))->toBe(['invoice 1 100', 'payment 1 -100'])
        ->and($client['closing'])->toBe(0.0)
        ->and($lines($staff))->toBe(['invoice 1 100', 'payment 1 -100', 'invoice 2 50', 'payment 2 -50', 'credit - -10'])
        ->and($staff['closing'])->toBe(10.0);
});

test('the client area lists and opens that site\'s quotes only', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, company TEXT, email TEXT, country TEXT, state TEXT)');
    $db->executeStatement('CREATE TABLE invoice_quote (id INTEGER PRIMARY KEY, hash TEXT, client_id INTEGER, site TEXT, first_name TEXT, last_name TEXT, company TEXT, email TEXT, country TEXT, currency TEXT, subject TEXT,
        stage TEXT, valid_until TEXT, proposal TEXT, customer_notes TEXT, admin_notes TEXT, taxname TEXT, taxrate REAL, invoice_id INTEGER, sent_at TEXT, accepted_at TEXT, declined_at TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE invoice_quote_item (id INTEGER PRIMARY KEY, quote_id INTEGER, position INTEGER, description TEXT, quantity INTEGER, price REAL, discount REAL, taxed INTEGER)');
    $db->insert('client', ['id' => 7, 'first_name' => 'Ada', 'last_name' => 'Lee', 'company' => '', 'email' => 'ada@example.com', 'country' => 'US']);
    foreach ([1 => 'shop/b', 2 => null, 3 => 'shop/c'] as $id => $site) {
        $db->insert('invoice_quote', ['id' => $id, 'hash' => str_repeat((string) $id, 40), 'client_id' => 7, 'site' => $site, 'currency' => 'USD', 'subject' => 'Quote ' . $id, 'stage' => 'delivered', 'proposal' => '', 'customer_notes' => '', 'admin_notes' => '', 'taxname' => '', 'taxrate' => 0, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
    }
    // Clientlix's own tables are there (Quotes::ensure()), as on an install.
    foreach (array_diff(array_keys(Clientlix\Mod\Clientlix\Service::tables()), $db->createSchemaManager()->listTableNames()) as $table) {
        $db->executeStatement('CREATE TABLE "' . $table . '" (id INTEGER)');
    }
    $di = container();
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->allows('getConnection')->andReturn($db)->getMock();
    $di['dbal'] = $db;
    scopeSites($di, scopeSiteB(), true);
    $guest = new Clientlix\Mod\Invoice\Api\Guest();
    $guest->setDi($di);
    $quoteByHash = static function (string $hash) use ($guest): string {
        try {
            return (string) (fn (): array => $this->quoteByHash(['hash' => $hash]))->call($guest)['id'];
        } catch (Clientlix\InformationException $e) {
            return $e->getMessage();
        }
    };

    expect(array_column(Clientlix\Mod\Invoice\Quotes::forClient($di, 7), 'id'))->toBe([1])
        ->and([$quoteByHash(str_repeat('1', 40)), $quoteByHash(str_repeat('2', 40)), $quoteByHash(str_repeat('3', 40))])->toBe(['1', 'Quote not found', 'Quote not found']);
});

test('the client area lists, opens and answers that site\'s tickets only, and a guest ticket link opens on its own site only', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE support_helpdesk (id INTEGER PRIMARY KEY, name TEXT, email TEXT, can_reopen INTEGER, close_after INTEGER, signature TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $db->insert('client', ['id' => 7, 'site' => 'shop/b']);
    $db->executeStatement('CREATE TABLE support_ticket (id INTEGER PRIMARY KEY, support_helpdesk_id INTEGER, client_id INTEGER, access_hash TEXT, author_name TEXT, author_email TEXT, priority INTEGER, subject TEXT, status TEXT,
        rel_type TEXT, rel_id INTEGER, rel_task TEXT, rel_new_value TEXT, rel_status TEXT, created_at TEXT, updated_at TEXT, site TEXT)');
    foreach ([1 => 'shop/b', 2 => null, 3 => 'shop/c'] as $id => $site) {
        $db->insert('support_ticket', ['id' => $id, 'client_id' => 7, 'site' => $site, 'subject' => 'Ticket ' . $id, 'status' => 'open']);
    }
    // Guest tickets: #4 on site B, #5 on site C.
    $db->insert('support_ticket', ['id' => 4, 'access_hash' => 'guest-b', 'site' => 'shop/b', 'subject' => 'Guest', 'status' => 'open']);
    $db->insert('support_ticket', ['id' => 5, 'access_hash' => 'guest-c', 'site' => 'shop/c', 'subject' => 'Guest', 'status' => 'open']);
    $config = Doctrine\ORM\ORMSetup::createAttributeMetadataConfig([PATH_MODS . '/Support/Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('Clientlix\\Tests\\ScopeProxies');
    $di = container();
    $di['dbal'] = $db;
    $di['em'] = new Doctrine\ORM\EntityManager($db, $config);
    scopeSites($di, scopeSiteB(), true);
    $service = new Clientlix\Mod\Support\Service();
    $service->setDi($di);
    $di['pager'] = Mockery::mock(Clientlix\Pagination::class)->allows('paginateMappedQuery')
        ->andReturnUsing(static fn (Doctrine\ORM\QueryBuilder $query): array => array_map(static fn ($t): int => (int) $t->getId(), $query->getQuery()->getResult()))->getMock();
    $api = new Clientlix\Mod\Support\Api\Client();
    $api->setDi($di);
    $api->setService($service);
    $api->setIdentity(scopeClient());
    $answer = static function (callable $call): string {
        try {
            $result = $call();

            return is_object($result) ? 'ticket ' . $result->getId() : json_encode($result);
        } catch (Clientlix\Exception $e) {
            return $e->getMessage();
        }
    };

    expect($api->ticket_get_list([]))->toBe([1])
        ->and($answer(fn () => $service->findOneByClient(scopeClient(), 1)))->toBe('ticket 1')
        ->and($answer(fn () => $service->findOneByClient(scopeClient(), 2)))->toBe('Ticket not found')
        ->and($answer(fn () => $api->ticket_reply(['id' => 3, 'content' => 'Hello'])))->toBe('Ticket not found')
        ->and($answer(fn () => $service->findOneByHash('guest-b')))->toBe('ticket 4')
        ->and($answer(fn () => $service->findOneByHash('guest-c')))->toBe('Guest ticket not found');
});

test('the client dashboard counts and lists that site\'s records only, and every record without a site module', function (bool $siteModule, array $expected): void {
    $di = container();
    $db = scopeDb();
    $di['dbal'] = $db;
    $support = Mockery::mock();
    $support->allows('ticketsEnabled')->andReturn(true);
    $support->allows('getBatchForApi')->andReturnUsing(static fn (array $ids): array => array_map('intval', $ids));
    $orders = Mockery::mock();
    $orders->allows('getBatchForApi')->andReturnUsing(static fn (array $ids): array => array_map('intval', $ids));
    $system = Mockery::mock();
    $system->allows('getParamValue')->andReturn(14);
    $services = ['support' => $support, 'order' => $orders, 'system' => $system, 'client' => Mockery::mock()->allows('toApiArray')->andReturn([])->getMock()];
    if ($siteModule) {
        scopeSites($di, scopeSiteB(), true, $services);
    } else {
        $extension = Mockery::mock()->allows('getCoreAndActiveModules')->andReturn([])->getMock();
        $di['mod_service'] = $di->protect(fn (string $module): object => $services[strtolower($module)] ?? $extension);
    }
    $di['loggedin_client'] = scopeClient();
    $expiring = [];
    $di['db']->allows('getAll')->andReturnUsing(static fn (string $sql, array $params): array => $db->fetchAllAssociative($sql, $params));
    $di['db']->allows('getCell')->andReturnUsing(static function (string $sql, array $params) use (&$expiring): int {
        $expiring = [str_contains($sql, "COALESCE(site, '') = :site_scope"), $params];

        return 0;
    });
    $index = new Clientlix\Mod\Index\Service();
    $index->setDi($di);
    $dashboard = $index->getDashboardData(scopeClient());

    expect([$dashboard['tickets']['total'], $dashboard['invoices']['total'], $dashboard['orders']['total'], $dashboard['recent_orders'], $dashboard['recent_tickets'], $expiring])->toBe($expected);
})->with([
    'a site that keeps its records apart' => [true, [1, 1, 1, [1], [1], [true, ['client_id' => 7, 'days' => 14, 'site_scope' => 'shop/b']]]],
    'no site module' => [false, [3, 3, 3, [3, 2, 1], [3, 2, 1], [false, ['client_id' => 7, 'days' => 14]]]],
]);

test('a service\'s add-ons on a site that keeps its records apart are those bought on that site', function (): void {
    $di = container();
    $di['dbal'] = scopeDb();
    scopeSites($di, scopeSiteB(), true);
    $order = static function (int $id): Model_ClientOrder {
        $model = new Model_ClientOrder();
        $model->loadBean(new Tests\Helpers\DummyBean());
        $model->id = $id;

        return $model;
    };
    // Add-ons #1 (site B), #2 (no site) and #3 (site C) of one service.
    $service = Mockery::mock(Clientlix\Mod\Order\Service::class);
    $service->allows('findForClientById')->andReturn($order(1));
    $service->allows('getOrderAddonsList')->andReturn([$order(1), $order(2), $order(3)]);
    $service->allows('toApiArray')->andReturnUsing(static fn (Model_ClientOrder $addon): array => ['id' => (int) $addon->id]);
    $api = new Clientlix\Mod\Order\Api\Client();
    $api->setDi($di);
    $api->setService($service);
    $api->setIdentity(scopeClient());

    expect($api->addons(['id' => 1]))->toBe([['id' => 1]]);
});

test('a payment receipt on a site that keeps its records apart opens for that site\'s invoices only', function (): void {
    $dir = sys_get_temp_dir() . '/cf-scope-receipts-' . bin2hex(random_bytes(4));
    putenv('CLIENTLIX_RECEIPT_DIR=' . $dir);
    mkdir($dir . '/7', 0700, true);
    // Client #7's receipts for invoice #1 (site B), #3 (site C) and #99 (deleted).
    foreach ([1 => 'a', 3 => 'c', 99 => 'd'] as $invoiceId => $letter) {
        file_put_contents($dir . '/7/' . str_repeat($letter, 32) . '.bin', '%PDF-');
        file_put_contents($dir . '/7/' . str_repeat($letter, 32) . '.json', json_encode(['client_id' => 7, 'invoice_id' => $invoiceId, 'name' => 'receipt', 'mime' => 'application/pdf']));
    }
    $di = container();
    $di['dbal'] = scopeDb();
    scopeSites($di, scopeSiteB(), true);
    $auth = Mockery::mock(Clientlix\Authorization::class);
    $auth->allows(['isClientLoggedIn' => true, 'isAdminLoggedIn' => false]);
    $di['auth'] = $auth;
    $di['is_client_logged'] = true;
    $di['loggedin_client'] = scopeClient();
    $controller = new Clientlix\Mod\Invoice\Controller\Client();
    $controller->setDi($di);
    $app = Mockery::mock(Clientlix\App::class);

    try {
        expect(array_map(static fn (string $letter): int => $controller->get_receipt($app, str_repeat($letter, 32))->getStatusCode(), ['a', 'c', 'd']))->toBe([200, 404, 404]);
    } finally {
        putenv('CLIENTLIX_RECEIPT_DIR');
        array_map('unlink', glob($dir . '/*/*') ?: []);
        array_map('rmdir', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
});

test('a ticket feedback link on a site that keeps its records apart opens for that site\'s tickets only', function (): void {
    $db = scopeDb();
    $db->executeStatement('ALTER TABLE support_ticket ADD COLUMN subject TEXT');
    $db->executeStatement('ALTER TABLE support_ticket ADD COLUMN created_at TEXT');
    $db->executeStatement('CREATE TABLE ' . Clientlix\Mod\Support\TicketFeedback::REQUESTS . ' (ticket_id INTEGER, token TEXT)');
    foreach ([1 => 'b', 3 => 'c'] as $ticketId => $letter) {
        $db->insert(Clientlix\Mod\Support\TicketFeedback::REQUESTS, ['ticket_id' => $ticketId, 'token' => str_repeat($letter, 64)]);
    }
    $di = container();
    $di['dbal'] = $db;
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->allows('getConnection')->andReturn($db)->getMock();
    scopeSites($di, scopeSiteB(), true);
    // The page and the submission both resolve the link here first.
    $ticketFor = static function (string $token) use ($di): string {
        try {
            return (string) Closure::bind(static fn (): array => Clientlix\Mod\Support\TicketFeedback::ticketForToken($di, $token), null, Clientlix\Mod\Support\TicketFeedback::class)()['id'];
        } catch (Clientlix\InformationException $e) {
            return $e->getMessage();
        }
    };

    expect([$ticketFor(str_repeat('b', 64)), $ticketFor(str_repeat('c', 64))])->toBe(['1', 'This feedback link is not valid.']);
});

test('a ticket attachment on a site that keeps its records apart opens for that site\'s tickets only, not for a deleted ticket', function (): void {
    $dir = sys_get_temp_dir() . '/cf-scope-files-' . bin2hex(random_bytes(4));
    putenv('CLIENTLIX_TICKET_FILES_DIR=' . $dir);
    mkdir($dir . '/7', 0700, true);
    $db = scopeDb();
    $db->executeStatement('CREATE TABLE support_ticket_file (id INTEGER PRIMARY KEY, token TEXT, client_id INTEGER, ticket_id INTEGER, message_id INTEGER, removed_at TEXT, name TEXT, mime TEXT)');
    // Client #7's files on ticket #1 (site B), #3 (site C) and #99 (deleted).
    foreach ([1 => 'a', 3 => 'c', 99 => 'd'] as $ticketId => $letter) {
        file_put_contents($dir . '/7/' . str_repeat($letter, 32), 'text');
        $db->insert('support_ticket_file', ['token' => str_repeat($letter, 32), 'client_id' => 7, 'ticket_id' => $ticketId, 'message_id' => 1, 'name' => 'a.txt', 'mime' => 'text/plain']);
    }
    $di = container();
    $di['dbal'] = $db;
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->allows('getConnection')->andReturn($db)->getMock();
    scopeSites($di, scopeSiteB(), true);
    $auth = Mockery::mock(Clientlix\Authorization::class);
    $auth->allows(['isClientLoggedIn' => true, 'isAdminLoggedIn' => false]);
    $di['auth'] = $auth;
    $di['loggedin_client'] = scopeClient();
    $controller = new Clientlix\Mod\Support\Controller\Client();
    $controller->setDi($di);
    $app = Mockery::mock(Clientlix\App::class);

    try {
        expect(array_map(static fn (string $letter): int => $controller->get_ticket_file($app, str_repeat($letter, 32))->getStatusCode(), ['a', 'c', 'd']))->toBe([200, 404, 404]);
    } finally {
        putenv('CLIENTLIX_TICKET_FILES_DIR');
        array_map('unlink', glob($dir . '/*/*') ?: []);
        array_map('rmdir', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
});

test('a client on a site that keeps its records apart cannot delete an email built on another site', function (): void {
    $db = scopeDb();
    $db->executeStatement('CREATE TABLE activity_client_email (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    foreach ([1 => 'shop/b', 3 => 'shop/c'] as $id => $site) {
        $db->insert('activity_client_email', ['id' => $id, 'client_id' => 7, 'site' => $site]);
    }
    $di = container();
    $di['dbal'] = $db;
    $removed = [];
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('remove')->andReturnUsing(static function (object $email) use (&$removed): void {
        $removed[] = $email;
    });
    $em->allows('flush');
    $di['em'] = $em;
    scopeSites($di, scopeSiteB(), true);
    $email = Mockery::mock(Clientlix\Mod\Email\Entity\ActivityClientEmail::class);
    $repository = Mockery::mock(Clientlix\Mod\Email\Repository\ActivityClientEmailRepository::class);
    $repository->allows('findOneForClientByIdOrFail')->andReturn($email);
    $api = new Clientlix\Mod\Email\Api\Client();
    $api->setDi($di);
    $api->setService(Mockery::mock(Clientlix\Mod\Email\Service::class)->allows('getActivityClientEmailRepository')->andReturn($repository)->getMock());
    $api->setIdentity(scopeClient());

    expect(fn () => $api->delete(['id' => 3]))->toThrow(Clientlix\InformationException::class, 'Email not found')
        ->and($removed)->toBe([])
        ->and($api->delete(['id' => 1]))->toBeTrue()
        ->and($removed)->toBe([$email]);
});

test('what a client makes on a primary site that keeps its records apart is the primary site\'s; staff\'s and other sites\' keep the client\'s', function (bool $strict, bool $staff, ?string $expected): void {
    $di = container();
    $db = scopeDb();
    $di['dbal'] = $db;
    scopeSites($di, null, $strict);
    $auth = Mockery::mock(Clientlix\Authorization::class);
    $auth->allows(['isClientLoggedIn' => true, 'isAdminLoggedIn' => $staff]);
    $di['auth'] = $auth;
    // A new invoice of client #7, whose own site is B (checkout or Add funds on the primary host).
    $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'site' => null]);
    Site::stamp($di, 'invoice', 10);

    expect($db->fetchOne('SELECT site FROM invoice WHERE id = 10'))->toBe($expected);
})->with([
    'a client on a strict primary site' => [true, false, null],
    'staff signed in as the client' => [true, true, 'shop/b'],
    'a primary site that does not keep records apart' => [false, false, 'shop/b'],
]);

/** Runs `$fn` with $di on the primary site (`$strict`: it keeps its records apart), client #7 signed in when `$client`. */
function scopePrimary(bool $strict, bool $client, callable $fn): mixed
{
    $di = container();
    $di['dbal'] = scopeDb();
    scopeSites($di, null, $strict);
    if ($client) {
        $auth = Mockery::mock(Clientlix\Authorization::class);
        $auth->allows(['isClientLoggedIn' => true, 'isAdminLoggedIn' => false]);
        $di['auth'] = $auth;
    }

    return $fn($di, $di['dbal']);
}

/** The key current() has inside Site::on() for record `$id` of `$type`, and the `site` an invoice made there gets. */
function scopeMadeOn(Pimple\Container $di, Connection $db, string $type, int $id): array
{
    $current = Site::on($di, $type, $id, static function () use ($di, $db): ?string {
        $db->insert('invoice', ['id' => 10, 'client_id' => 7]);
        Site::stamp($di, 'invoice', 10);

        return Site::current($di)->key;
    });

    return [$current, $db->fetchOne('SELECT site FROM invoice WHERE id = 10')];
}

test('a renewal invoice of an order without a site is the primary site\'s while the primary site keeps its records apart, from cron and from the client', function (bool $strict, bool $client, ?string $expected): void {
    // Order #2 has no site; its client is on site B.
    expect(scopePrimary($strict, $client, static fn (Pimple\Container $di, Connection $db): array => scopeMadeOn($di, $db, 'order', 2)))->toBe([$expected, $expected]);
})->with([
    'cron on a strict primary site' => [true, false, null],
    'Renew Now on a strict primary site' => [true, true, null],
    'cron on a primary site that does not keep records apart' => [false, false, 'shop/b'],
]);

test('the email about an invoice without a site links to the primary site while the primary site keeps its records apart', function (bool $strict, ?string $expected): void {
    expect(scopePrimary($strict, false, static fn (Pimple\Container $di): ?string => Site::forRecord($di, 'invoice', 2)->key))->toBe($expected);
})->with([
    'a strict primary site' => [true, null],
    'a primary site that does not keep records apart' => [false, 'shop/b'],
]);

test('cron started from a client\'s browser on a strict primary site makes each invoice on its own record\'s site', function (): void {
    [$renewal, $other] = scopePrimary(true, true, static function (Pimple\Container $di, Connection $db): array {
        $di['is_cron'] = true;
        // Order #1 is on site B; invoice #11 is made outside on() for client #7 (site B).
        $renewal = scopeMadeOn($di, $db, 'order', 1);
        $db->insert('invoice', ['id' => 11, 'client_id' => 7]);
        Site::stamp($di, 'invoice', 11);

        return [$renewal, $db->fetchOne('SELECT site FROM invoice WHERE id = 11')];
    });

    expect($renewal)->toBe(['shop/b', 'shop/b'])->and($other)->toBe('shop/b');
});

test('a credit note a client causes on a strict primary site is on its source invoice\'s site', function (): void {
    // Invoice #1 (the source) is on site B.
    expect(scopePrimary(true, true, static fn (Pimple\Container $di, Connection $db): array => scopeMadeOn($di, $db, 'invoice', 1)))->toBe(['shop/b', 'shop/b']);
});

test('Pay all groups primary invoices on the strict primary site even when the client is on site B', function (bool $staff): void {
    $di = container();
    $db = scopeDb();
    $di['dbal'] = $db;
    $db->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, currency TEXT, status TEXT, txn_status TEXT, created_at TEXT)');
    $db->update('invoice', ['site' => null], ['id' => 3]);
    $db->update('invoice', ['currency' => 'USD'], ['client_id' => 7]);
    $amounts = [2 => 60.0, 3 => 50.0];
    // Site B already has a grouped invoice for the same invoices and amounts.
    foreach ($amounts as $id => $amount) {
        $db->insert('invoice_item', ['invoice_id' => 1, 'type' => 'deposit', 'task' => MassPay::TASK . $id, 'price' => $amount, 'quantity' => 1]);
    }
    $invoices = Mockery::mock(Clientlix\Mod\Invoice\Service::class);
    $invoices->allows('getBalanceDue')->andReturnUsing(static fn (Model_Invoice $invoice): float => $amounts[$invoice->id]);
    $invoices->allows('setInvoiceDefaults')->andReturnNull();
    scopeSites($di, null, true, ['invoice' => $invoices]);
    $di['db']->allows('getExistingModelById')->andReturnUsing(static fn (string $type, int $id): Model_Invoice => model(Model_Invoice::class, ['id' => $id]));
    $auth = Mockery::mock(Clientlix\Authorization::class);
    $auth->allows(['isClientLoggedIn' => true, 'isAdminLoggedIn' => $staff]);
    $di['auth'] = $auth;
    $client = scopeClient();
    $client->currency = 'USD';

    expect(MassPay::payAllHere($di, 7))->toBeTrue();
    $group = MassPay::create($di, $client, [], true);

    expect($db->fetchOne('SELECT site FROM invoice WHERE id = ?', [$group->id]))->toBeNull()
        ->and(MassPay::lines($di, (int) $group->id))->toBe($amounts);
})->with(['the client' => [false], 'staff signed in as the client' => [true]]);

test('the client bell and the Emails page on a site that keeps its records apart show that site\'s notices and emails only', function (?bool $primaryStrict, array $stamped, array $bell): void {
    $db = scopeDb();
    $db->executeStatement('CREATE TABLE mod_clientlix_notification (id INTEGER PRIMARY KEY AUTOINCREMENT, audience TEXT, recipient_id INTEGER, kind TEXT, params TEXT, url TEXT, dedupe TEXT, created_at TEXT, read_at TEXT, site TEXT)');
    $db->executeStatement('CREATE TABLE activity_client_email (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    foreach ([1 => 'shop/b', 2 => null, 3 => 'shop/c'] as $id => $site) {
        $db->insert('activity_client_email', ['id' => $id, 'client_id' => 7, 'site' => $site]);
    }
    $di = container();
    $di['dbal'] = $db;
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->allows('getConnection')->andReturn($db)->getMock();
    scopeSites($di, scopeSiteB(), true, primaryStrict: $primaryStrict);
    $notices = Clientlix\Mod\Clientlix\Notifications::class;
    // Notices about invoice #1 (site B), #2 (the primary site), #3 (site C), and one about no record.
    foreach ([1, 2, 3] as $id) {
        $notices::client($di, 7, 'invoice_paid', ['number' => (string) $id], 'invoice/h' . $id, record: ['invoice', $id]);
    }
    $notices::client($di, 7, 'balance_low', ['balance' => '1', 'threshold' => '5'], 'client/balance');
    $repository = Mockery::mock(Clientlix\Mod\Email\Repository\ActivityClientEmailRepository::class);
    $listed = null;
    $repository->allows('getSearchQueryBuilder')->andReturnUsing(function (array $data) use (&$listed): Doctrine\ORM\QueryBuilder {
        $listed = $data['bf_site_ids'];

        return Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    });
    $email = Mockery::mock(Clientlix\Mod\Email\Entity\ActivityClientEmail::class);
    $email->allows('toApiArray')->andReturn(['id' => 1]);
    $repository->allows('findOneForClientByIdOrFail')->andReturn($email);
    $di['pager'] = Mockery::mock(Clientlix\Pagination::class)->allows('paginateDoctrineQuery')->andReturn(['list' => []])->getMock();
    $api = new Clientlix\Mod\Email\Api\Client();
    $api->setDi($di);
    $api->setService(Mockery::mock(Clientlix\Mod\Email\Service::class)->allows('getActivityClientEmailRepository')->andReturn($repository)->getMock());
    $api->setIdentity(scopeClient());
    $open = static function (int $id) use ($api): string {
        try {
            return json_encode($api->get(['id' => $id]));
        } catch (Clientlix\InformationException $e) {
            return $e->getMessage();
        }
    };
    $api->get_list([]);

    // An email keeps the site it was built on (none: the primary site's), whatever its client's site.
    expect($db->fetchFirstColumn('SELECT site FROM mod_clientlix_notification ORDER BY id'))->toBe($stamped)
        ->and(array_column($notices::latest($di, $notices::CLIENT, 7, static fn (string $url): string => $url, 10), 'url'))->toBe($bell)
        ->and($notices::url($di, $notices::CLIENT, 7, 3))->toBeNull()
        ->and($listed)->toBe([1])
        ->and([$open(1), $open(2), $open(3)])->toBe(['{"id":1}', 'Email not found', 'Email not found']);
})->with([
    'the primary site keeps its records apart' => [null, ['shop/b', '', 'shop/c', null], ['client/balance', 'invoice/h1']],
    'the primary site shares its records' => [false, ['shop/b', 'shop/b', 'shop/c', null], ['client/balance', 'invoice/h2', 'invoice/h1']],
]);

test('checkout and Add funds offer the methods of the site the new invoice goes on: a client on a strict primary site the primary site\'s', function (bool $strict, bool $client, ?string $expected): void {
    // Client #7 is on site B (Clientlix\Site::forNew(), as stamp() saves the invoice).
    expect(scopePrimary($strict, $client, static fn (Pimple\Container $di): ?string => Site::forNew($di, 7)->key))->toBe($expected);
})->with([
    'a client on a strict primary site' => [true, true, null],
    'no client signed in on a strict primary site' => [true, false, 'shop/b'],
    'a client on a primary site that does not keep records apart' => [false, true, 'shop/b'],
]);

test('a logged email is sent again on the site it was built on: one without a site is the primary site\'s while the primary site keeps its records apart', function (bool $strict, ?int $clientId, ?string $own, bool $onSiteB, ?string $expected): void {
    $di = container();
    $db = scopeDb();
    $db->executeStatement('CREATE TABLE activity_client_email (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    // Client #7 is on site B, client #8 on the primary site; email #2 is theirs (or a guest's) with its own site `$own`.
    $db->insert('client', ['id' => 8, 'site' => null]);
    $db->insert('activity_client_email', ['id' => 2, 'client_id' => $clientId, 'site' => $own]);
    $di['dbal'] = $db;
    // The app logger takes printf-style arguments (the container's PSR logger does not).
    $di['logger'] = new class {
        public function __call(string $name, array $arguments): static
        {
            return $this;
        }
    };
    $client = Mockery::mock(Clientlix\Mod\Client\Service::class);
    $client->allows('get')->andReturn(scopeClient());
    $client->allows('toApiArray')->andReturn(['first_name' => 'A', 'last_name' => 'B']);
    scopeSites($di, $onSiteB ? scopeSiteB() : null, $strict, ['client' => $client]);
    $services = $di['mod_service'];
    $extension = Mockery::mock();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $extension->allows('isExtensionActive')->andReturn(false);
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => strtolower($module) === 'extension' ? $extension : $services($module, $sub));
    $sentOn = [];
    $service = Mockery::mock(Clientlix\Mod\Email\Service::class)->makePartial();
    $service->allows('sendMail')->andReturnUsing(static function () use ($di, &$sentOn): bool {
        $sentOn[] = Site::current($di)->key;

        return true;
    });
    $service->setDi($di);
    $email = new Clientlix\Mod\Email\Entity\ActivityClientEmail();
    Tests\Helpers\setEntityId($email, 2);
    $email->setClientId($clientId);
    $email->setSender('sender@example.test');
    $email->setRecipients('client@example.test');
    $email->setSubject('Invoice');
    $email->setContentHtml('<p>Body</p>');

    expect(withAppEnv('prod', fn (): bool => $service->resend($email)))->toBeTrue()
        ->and($sentOn)->toBe([$expected]);
})->with([
    'a client of site B, no site of its own, a strict primary site' => [true, 7, null, false, null],
    'a client of site B, no site of its own, a primary site that does not keep records apart' => [false, 7, null, false, 'shop/b'],
    'a client of the primary site, built on site B' => [false, 8, 'shop/b', false, 'shop/b'],
    'a guest, no site of its own, staff on site B, a strict primary site' => [true, null, null, true, null],
    'a guest, no site of its own, staff on site B, a primary site that does not keep records apart' => [false, null, null, true, null],
]);
