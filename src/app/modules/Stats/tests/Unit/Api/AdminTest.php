<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use function Tests\Helpers\container;

test('gets dependency injection container', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $di = container();
    $api->setDi($di);
    $getDi = $api->getDi();
    expect($getDi)->toBe($di);
});

test('gets summary', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getSummary');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->get_summary();
    expect($result)->toBeArray();
});

test('gets summary income', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getSummaryIncome');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->get_summary_income();
    expect($result)->toBeArray();
});

test('gets order statuses', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getOrdersStatuses');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_orders_statuses($data);
    expect($result)->toBeArray();
});

test('gets product summary', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getProductSummary');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_product_summary($data);
    expect($result)->toBeArray();
});

test('gets product sales', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getProductSales');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_product_sales($data);
    expect($result)->toBeArray();
});

test('gets income vs refunds', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('incomeAndRefundStats');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_income_vs_refunds($data);
    expect($result)->toBeArray();
});

test('gets refunds', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getRefunds');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_refunds($data);
    expect($result)->toBeArray();
});

test('gets income', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getIncome');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_income($data);
    expect($result)->toBeArray();
});

test('gets orders', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getTableStats');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_orders($data);
    expect($result)->toBeArray();
});

test('gets clients', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getTableStats');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_clients($data);
    expect($result)->toBeArray();
});

test('gets client countries', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getClientCountries');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->client_countries($data);
    expect($result)->toBeArray();
});

test('gets sales countries', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getSalesByCountry');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->sales_countries($data);
    expect($result)->toBeArray();
});

test('gets invoices', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getTableStats');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_invoices($data);
    expect($result)->toBeArray();
});

test('gets tickets', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Stats\Api\Admin());
    $serviceMock = Mockery::mock(Clientlix\Mod\Stats\Service::class);
    /** @var Mockery\Expectation $expectation */
    $expectation = $serviceMock->shouldReceive('getTableStats');
    $expectation->atLeast()->once();
    $expectation->andReturn([]);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->get_tickets($data);
    expect($result)->toBeArray();
});

test('stats count each aggregate within the requested site', function (string $endpoint, array $data, array $expected): void {
    $di = container();
    $auth = Mockery::mock();
    $auth->shouldReceive('isAdminLoggedIn')->andReturn(true);
    $di['auth'] = $auth;
    $admin = Mockery::mock();
    $admin->id = 42;
    $admin->shouldReceive('isCron')->andReturn(false);
    $di['loggedin_admin'] = $admin;
    $di['request_cache'] = new ArrayObject([
        'site.providers' => ['multibrand'],
        'site.names' => ['multibrand/alpha' => 'Alpha', 'multibrand/beta' => 'Beta'],
        'site.staff.view' => ['multibrand/alpha', 'multibrand/beta'],
    ]);
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->getNativeConnection()->sqliteCreateFunction('DATE_FORMAT', static fn (string $date): string => substr($date, 0, 10), 2);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT, country TEXT)');
    $db->executeStatement("INSERT INTO client VALUES (1, 'multibrand/alpha', 'US'), (2, 'multibrand/beta', 'CA'), (3, NULL, 'GB')");
    $db->executeStatement('CREATE TABLE invoice (client_id INTEGER, site TEXT, approved INTEGER, status TEXT, base_income INTEGER, base_refund INTEGER)');
    $db->executeStatement("INSERT INTO invoice VALUES (2, 'multibrand/alpha', 1, 'paid', 20, 1), (1, NULL, 1, 'refunded', 5, 5), (1, 'multibrand/beta', 1, 'paid', 30, 0), (3, NULL, 1, 'paid', 100, 0)");
    $db->executeStatement('CREATE TABLE client_order (client_id INTEGER, site TEXT, product_id INTEGER, title TEXT, status TEXT, created_at TEXT)');
    $db->executeStatement("INSERT INTO client_order VALUES (2, 'multibrand/alpha', 1, 'Hosting', 'active', '2026-11-01'), (1, 'multibrand/beta', 2, 'VPS', 'active', '2026-11-01')");
    $db->executeStatement('CREATE TABLE support_ticket (client_id INTEGER, site TEXT, created_at TEXT)');
    $db->executeStatement("INSERT INTO support_ticket VALUES (2, 'multibrand/alpha', '2026-11-01'), (1, 'multibrand/beta', '2026-11-01')");
    $di['dbal'] = $db;

    $service = new Clientlix\Mod\Stats\Service();
    $service->setDi($di);
    $api = new Clientlix\Mod\Stats\Api\Admin();
    $api->setDi($di);
    $api->setService($service);

    $dates = ['date_from' => '2026-11-01', 'date_to' => '2026-11-01'];
    $result = $api->{$endpoint}($data + $dates);

    if ($endpoint === 'get_tickets') {
        $result = array_column($result, 1);
    }

    expect($result)->toEqual($expected);
})->with([
    'income uses the invoice site and the client site for unstamped invoices' => ['get_income_vs_refunds', ['site' => 'multibrand/alpha'], ['refund' => 6, 'income' => 25]],
    'product sales use the order site' => ['get_product_sales', ['site' => 'multibrand/alpha'], ['Hosting' => 1]],
    'countries count clients at home regardless of their orders' => ['client_countries', ['site' => 'multibrand/alpha'], ['US' => 1]],
    'tickets use the ticket site' => ['get_tickets', ['site' => 'multibrand/alpha'], [1]],
    'omitting site keeps the existing staff figures' => ['get_income_vs_refunds', [], ['refund' => 6, 'income' => 55]],
]);
