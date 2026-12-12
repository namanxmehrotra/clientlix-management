<?php

declare(strict_types=1);

use Clientlix\InformationException;
use Clientlix\Mod\Clientlix\Hostfact\Api;
use Clientlix\Mod\Clientlix\Hostfact\Snapshot;
use Clientlix\Mod\Clientlix\Whmcs\Run;
use Clientlix\Mod\Clientlix\Whmcs\Source;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

test('HostFact pages and details become a WHMCS snapshot with the original billing amounts', function (): void {
    $debtors = [
        ['Identifier' => 11, 'DebtorCode' => 'D-11'],
        ['Identifier' => 27, 'DebtorCode' => 'D-27'],
    ];
    $clients = [
        11 => [
            'CompanyName' => 'Meadow Networks', 'CompanyNumber' => '87650123', 'TaxNumber' => 'NL012345678B98',
            'Initials' => 'Noor', 'SurName' => 'Vos', 'EmailAddress' => 'noor@example.test; office@example.test',
            'InvoiceEmailAddress' => 'accounts@example.test', 'Address' => 'Meadow 12', 'ZipCode' => '1234 AB', 'City' => 'Utrecht', 'Country' => 'NL',
            'PhoneNumber' => '+31.301234567', 'MobileNumber' => '+31.612345678', 'Website' => 'https://meadow.example.test',
            'Comment' => 'Send statements to accounts.', 'DefaultLanguage' => 'nl_NL', 'Taxable' => 'auto', 'ActiveLogin' => 'yes',
            'Groups' => [4 => ['id' => 4, 'GroupName' => 'Business'], 6 => ['id' => 6, 'GroupName' => 'Hosting']],
            'Created' => '2025-01-02 08:00:00', 'Modified' => '2026-01-10 08:00:00',
        ] + $debtors[0],
        27 => [
            'Initials' => 'Eli', 'SurName' => 'Reed', 'EmailAddress' => 'eli@example.test', 'Country' => 'BE',
            'DefaultLanguage' => 'en_EN', 'MobileNumber' => '+32.470123456', 'Taxable' => 'no', 'ActiveLogin' => 'no', 'Created' => '2025-02-03 08:00:00',
        ] + $debtors[1],
        35 => ['Identifier' => 35, 'DebtorCode' => 'D-35', 'EmailAddress' => 'archived@example.test', 'Country' => 'NL', 'Created' => '2025-02-04 08:00:00'],
        37 => ['Identifier' => 37, 'DebtorCode' => 'D-37', 'EmailAddress' => 'hosting@example.test', 'Created' => '2025-02-04 08:00:00'],
        38 => ['Identifier' => 38, 'DebtorCode' => 'D-38', 'EmailAddress' => 'domain@example.test', 'Created' => '2025-02-04 08:00:00'],
    ];
    $hostingBill = [
        'ProductCode' => 'H-1', 'Description' => 'Managed hosting', 'PriceExcl' => '100', 'TaxPercentage' => '21',
        'DiscountPercentage' => 10, 'Periods' => 3, 'Periodic' => 'm', 'StartPeriod' => '2026-10-01',
        'EndPeriod' => '2027-01-01', 'NextDate' => '2026-09-25', 'TerminationDate' => '',
    ];
    $domainBill = [
        'ProductCode' => 'D-NL', 'Description' => '.nl renewal', 'PriceExcl' => '30', 'TaxPercentage' => '21',
        'DiscountPercentage' => 0, 'Periods' => 1, 'Periodic' => 't', 'StartPeriod' => '2028-04-01',
        'EndPeriod' => '2030-04-01', 'NextDate' => '2028-03-25', 'TerminationDate' => '',
    ];
    $paid = [
        'Identifier' => 71, 'InvoiceCode' => 'MV-0071', 'Status' => 4, 'Debtor' => 11, 'Date' => '2026-01-01', 'PayBefore' => '2026-01-15',
        'AmountExcl' => '270.00', 'AmountTax' => '56.70', 'AmountIncl' => '326.70', 'AmountPaid' => '0.00', 'PayDate' => '',
        'PaymentMethod' => 'wire', 'TransactionID' => 'receipt-71', 'VatCalcMethod' => 'incl',
        'InvoiceLines' => [[
            'Date' => '2026-01-01', 'Number' => 1, 'ProductCode' => 'H-1', 'Description' => 'Managed hosting', 'PriceExcl' => 100,
            'DiscountPercentage' => 10, 'TaxPercentage' => 21, 'Periods' => 3, 'Periodic' => 'm', 'PeriodicID' => 51,
            'StartPeriod' => '2026-01-01', 'EndPeriod' => '2026-04-01',
            'NoDiscountAmountExcl' => 300, 'DiscountAmountExcl' => -30,
        ]],
    ];
    $partial = [
        'Identifier' => 72, 'InvoiceCode' => 'MV-0072', 'Status' => 3, 'Debtor' => 27, 'Date' => '2026-02-01', 'PayBefore' => '2026-02-15',
        'AmountExcl' => '108.00', 'AmountTax' => '9.72', 'AmountIncl' => '117.72', 'AmountPaid' => '20.00', 'PayDate' => '2026-02-06',
        'PaymentMethod' => 'ideal', 'TransactionID' => 'receipt-72', 'VatCalcMethod' => 'excl', 'Discount' => 10,
        'Description' => 'February support', 'Comment' => 'Paid in part.',
        'InvoiceLines' => [
            ['Number' => 2, 'ProductCode' => 'SUP', 'Description' => 'Support', 'PriceExcl' => 62.5, 'DiscountPercentage' => 20, 'TaxPercentage' => 9, 'PeriodicID' => 51, 'NoDiscountAmountExcl' => 125, 'DiscountAmountExcl' => -25],
            ['Number' => 1, 'Description' => 'Domain renewal', 'PriceExcl' => 20, 'TaxPercentage' => 9, 'PeriodicID' => 52, 'NoDiscountAmountExcl' => 20, 'DiscountAmountExcl' => 0],
        ],
    ];
    $credit = [
        'Identifier' => 73, 'InvoiceCode' => 'MV-0073', 'Status' => 8, 'Debtor' => 11, 'Date' => '2026-02-08',
        'AmountExcl' => '-10.00', 'AmountTax' => '-2.10', 'AmountIncl' => '-12.10', 'AmountPaid' => 0, 'VatCalcMethod' => 'excl',
        'InvoiceLines' => [
            ['Number' => 1, 'Description' => 'Service credit', 'PriceExcl' => -14.95, 'DiscountPercentage' => 10, 'TaxPercentage' => 21, 'NoDiscountAmountExcl' => -14.95, 'DiscountAmountExcl' => 1.50],
            ['Number' => 1, 'Description' => 'Offset', 'PriceExcl' => 3.45, 'TaxPercentage' => 21, 'NoDiscountAmountExcl' => 3.45, 'DiscountAmountExcl' => 0],
        ],
    ];
    $draft = [
        'Identifier' => 77, 'InvoiceCode' => '[concept]0016', 'Status' => 0, 'Debtor' => 11, 'Date' => '2026-03-20',
        'AmountExcl' => '300.00', 'AmountIncl' => '300.00',
        'InvoiceLines' => [
            ['PeriodicID' => 51, 'Description' => 'Managed hosting', 'StartPeriod' => '2026-04-01', 'EndPeriod' => '2026-07-01', 'NoDiscountAmountExcl' => 270, 'DiscountAmountExcl' => 0],
            ['PeriodicID' => 52, 'Description' => 'Domain renewal', 'StartPeriod' => '2026-04-01', 'EndPeriod' => '2028-04-01', 'NoDiscountAmountExcl' => 30, 'DiscountAmountExcl' => 0],
        ],
    ];
    $lists = [
        'debtor' => $debtors,
        'product' => [
            ['Identifier' => 31, 'ProductCode' => 'H-1', 'ProductName' => 'Managed hosting', 'ProductType' => 'hosting', 'PackageID' => 4, 'PriceExcl' => 100, 'PricePeriod' => 'k', 'TaxPercentage' => 21],
            ['Identifier' => 32, 'ProductCode' => 'D-NL', 'ProductName' => 'NL domain', 'ProductType' => 'domain', 'ProductTld' => 'nl', 'PriceExcl' => 30, 'PricePeriod' => 't', 'TaxPercentage' => 21],
            ['Identifier' => 33, 'ProductCode' => 'SUP', 'ProductName' => 'Support', 'ProductType' => 'other', 'PriceExcl' => 25, 'PricePeriod' => 'w', 'TaxPercentage' => 9],
        ],
        'subscription' => [
            ['Identifier' => 51, 'Debtor' => 11, 'PeriodicType' => 'hosting', 'Reference' => 41, 'Status' => 'active'] + $hostingBill,
            ['Identifier' => 52, 'Debtor' => 11, 'PeriodicType' => 'domain', 'Reference' => 61, 'Status' => 'active'] + $domainBill,
            ['Identifier' => 53, 'Debtor' => 27, 'PeriodicType' => 'other', 'Status' => 'terminated', 'ProductCode' => 'SUP', 'PriceExcl' => 60, 'Periodic' => '', 'TerminationDate' => '2026-02-01'],
            ['Identifier' => 54, 'Debtor' => 35, 'PeriodicType' => 'other', 'Status' => 'active', 'ProductCode' => '', 'PriceExcl' => 15, 'Periodic' => 'm'],
            ['Identifier' => 55, 'Debtor' => 11, 'PeriodicType' => 'other', 'Status' => 'active', 'ProductCode' => 'UNKNOWN', 'PriceExcl' => 20, 'Periodic' => 'j'],
            ['Identifier' => 56, 'Debtor' => 11, 'PeriodicType' => 'other', 'Status' => 'active', 'ProductCode' => 'H-1', 'Description' => 'Website maintenance', 'PriceExcl' => 121, 'Periodic' => 'j'],
        ],
        'hosting' => [
            ['Identifier' => 41, 'Debtor' => 11, 'Username' => 'meadow', 'Domain' => 'meadow.nl', 'Package' => 4, 'Server' => 5, 'Status' => 5, 'Subscription' => $hostingBill],
            ['Identifier' => 42, 'Debtor' => 37, 'Username' => 'fern', 'Package' => 8, 'Status' => 4, 'Subscription' => ['ProductCode' => '', 'PriceExcl' => 165, 'Periodic' => 'j']],
            ['Identifier' => 43, 'Debtor' => 11, 'Username' => 'oak', 'Package' => 10, 'Status' => 4, 'Subscription' => ['ProductCode' => '', 'PriceExcl' => 175, 'Periodic' => 'j']],
            ['Identifier' => 44, 'Debtor' => 11, 'Username' => 'birch', 'Package' => 8, 'Status' => 1, 'Subscription' => ['ProductCode' => '', 'PriceExcl' => 165, 'Periodic' => 'j']],
            ['Identifier' => 45, 'Debtor' => 36, 'Username' => 'elm', 'Package' => 8, 'Status' => 4],
        ],
        'domain' => [
            ['Identifier' => 61, 'Debtor' => 11, 'Domain' => 'meadow', 'Tld' => 'nl', 'RegistrationDate' => '2025-04-01', 'ExpirationDate' => '2027-04-01', 'Status' => 4, 'Registrar' => 3, 'RegistrarName' => 'Example registrar', 'HostingID' => 41, 'Subscription' => $domainBill, 'DomainAutoRenew' => 'off'],
            ['Identifier' => 62, 'Debtor' => 38, 'Domain' => 'orchard.nl', 'Tld' => 'nl', 'ExpirationDate' => '2026-01-15', 'Status' => 4],
            ['Identifier' => 63, 'Debtor' => 36, 'Domain' => 'elm.nl', 'Tld' => 'nl', 'Status' => 4],
        ],
        'invoice' => [
            $paid, ['Identifier' => 72], $credit,
            ['Identifier' => 74, 'InvoiceCode' => 'MV-0074', 'Debtor' => 36] + $paid,
            ['Identifier' => 75, 'InvoiceCode' => 'MV-0075', 'Debtor' => 35, 'TransactionID' => 'receipt-75'] + $paid,
            ['Identifier' => 76, 'InvoiceCode' => 'MV-0076', 'Debtor' => 36] + $credit,
            $draft,
            [
                'Identifier' => 78, 'InvoiceCode' => 'MV-0078', 'Status' => 1, 'Date' => '2026-06-20', 'AmountExcl' => '270.00', 'AmountIncl' => '270.00',
                'InvoiceLines' => [['StartPeriod' => '2026-07-01', 'EndPeriod' => '2026-10-01'] + $draft['InvoiceLines'][0]],
            ] + $draft,
            [
                'Identifier' => 79, 'InvoiceCode' => 'MV-0079', 'Status' => 2, 'Date' => '2025-09-20', 'AmountExcl' => '270.00', 'AmountIncl' => '270.00',
                'InvoiceLines' => [['StartPeriod' => '2025-10-01', 'EndPeriod' => '2026-01-01'] + $draft['InvoiceLines'][0]],
            ] + $draft,
        ],
    ];
    $plurals = ['debtor' => 'debtors', 'product' => 'products', 'subscription' => 'subscriptions', 'hosting' => 'hosting', 'domain' => 'domains', 'invoice' => 'invoices'];
    $requests = [];
    $di = new Pimple\Container();
    $di['http_client'] = new MockHttpClient(function (string $method, string $url, array $options) use ($lists, $plurals, $clients, $partial, &$requests): MockResponse {
        expect($method)->toBe('POST')->and($url)->toBe('https://billing.example.test/Pro/apiv2/api.php');
        parse_str($options['body'], $params);
        expect($params['api_key'])->toBe('test+key=')->and($params)->not->toHaveKey('GetPassword');
        $controller = $params['controller'];
        $reply = ['status' => 'success'];
        if ($params['action'] === 'list') {
            expect($params)->toMatchArray(['sort' => 'Identifier', 'order' => 'ASC', 'limit' => '1000']);
            $offset = (int) $params['offset'];
            $requests[] = "$controller/list/$offset";
            $rows = array_slice($lists[$controller], $offset, 2);
            $reply += [$plurals[$controller] => $rows, 'totalresults' => count($lists[$controller]), 'currentresults' => count($rows), 'offset' => $offset];
        } else {
            expect($params['action'])->toBe('show');
            $id = (int) $params['Identifier'];
            $requests[] = "$controller/show/$id";
            if ($controller === 'debtor' && $id === 36) {
                $status = array_count_values($requests)['debtor/show/36'] === 1 ? 500 : 200;

                return new MockResponse('{"status":"error","errors":["Debtor not found"]}', ['http_code' => $status]);
            }
            $reply[$controller] = match ("$controller/$id") {
                'debtor/11', 'debtor/27', 'debtor/35', 'debtor/37', 'debtor/38' => $clients[$id],
                'invoice/72' => $partial,
            };
        }

        return new MockResponse(json_encode($reply, JSON_THROW_ON_ERROR));
    });
    $target = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $target->executeStatement('CREATE TABLE mod_clientlix_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $target->executeStatement('CREATE TABLE ' . Run::WARNINGS . ' (id INTEGER PRIMARY KEY, source TEXT, step TEXT, message TEXT, created_at TEXT)');
    $target->executeStatement('CREATE TABLE currency (code TEXT, format_pattern TEXT, fraction_digits INTEGER, is_default INTEGER)');
    $target->insert('currency', ['code' => 'EUR', 'format_pattern' => '€{amount}', 'is_default' => 1]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($target);
    $di['em'] = $em;

    $dir = sys_get_temp_dir() . '/cf-hostfact-test-' . getmypid();
    $previousDir = getenv('CLIENTLIX_BACKUP_DIR');
    putenv('CLIENTLIX_BACKUP_DIR=' . $dir);
    try {
        expect(fn () => Snapshot::fetch($di, 'https://billing.example.test/Pro/apiv2/api.php/', 'test+key='))
            ->toThrow(InformationException::class, 'HostFact answered 500 for debtor/show.');
        for ($call = 0; $call < 20; ++$call) {
            $state = Snapshot::fetch($di, 'https://billing.example.test/Pro/apiv2/api.php/', 'test+key=', 0.000001);
            if ($state['finished_at'] !== null) {
                break;
            }
        }
        expect($state['finished_at'])->not->toBeNull();
        expect($call)->toBeGreaterThan(0);
        expect($requests)->toBe([
            'product/list/0', 'product/list/2', 'debtor/list/0', 'debtor/show/11', 'debtor/show/27',
            'subscription/list/0', 'subscription/list/2', 'debtor/show/35', 'subscription/list/4', 'hosting/list/0', 'debtor/show/37', 'hosting/list/2',
            'hosting/list/4', 'debtor/show/36', 'hosting/list/4', 'debtor/show/36', 'domain/list/0', 'debtor/show/38', 'domain/list/2',
            'invoice/list/0', 'invoice/show/72', 'invoice/list/2', 'invoice/list/4', 'invoice/list/6', 'invoice/list/8',
        ]);
        $source = Source::open($di, ['hostfact' => 1]);
        $db = $source->connection();

        $client = $db->fetchAssociative('SELECT * FROM tblclients WHERE id = 11');
        expect($client)->toMatchArray(['firstname' => 'Noor', 'lastname' => 'Vos', 'companyname' => 'Meadow Networks', 'tax_id' => 'NL012345678B98', 'email' => 'noor@example.test', 'country' => 'NL', 'groupid' => 4, 'status' => 'Active', 'language' => 'nl_NL', 'currency' => 1])
            ->and($client['notes'])->toContain('87650123', 'https://meadow.example.test', '+31.612345678')
            ->and(password_get_info($client['password'])['algo'])->toBe(PASSWORD_BCRYPT)
            ->and($db->fetchAssociative('SELECT status, taxexempt, phonenumber, language FROM tblclients WHERE id = 27'))->toBe(['status' => 'Inactive', 'taxexempt' => 1, 'phonenumber' => '+32.470123456', 'language' => 'english'])
            ->and($db->fetchFirstColumn('SELECT client_id FROM tblusers_clients WHERE owner = 1'))->toBe([11])
            ->and($db->fetchFirstColumn('SELECT email FROM tblcontacts WHERE invoiceemails = 1'))->toBe(['accounts@example.test'])
            ->and($db->fetchAssociative('SELECT note, modified FROM tblnotes WHERE userid = 11'))->toBe(['note' => 'Send statements to accounts.', 'modified' => '2026-01-10 08:00:00'])
            ->and($db->fetchAssociative('SELECT code, prefix, format FROM tblcurrencies WHERE "default" = 1'))->toBe(['code' => 'EUR', 'prefix' => '€', 'format' => 1]);

        expect($db->fetchOne("SELECT quarterly FROM tblpricing WHERE type = 'product'"))->toBe(100.0)
            ->and($db->fetchFirstColumn("SELECT qsetupfee FROM tblpricing WHERE type IN ('domainregister', 'domainrenew') ORDER BY type"))->toBe([30.0, 30.0])
            ->and($db->fetchFirstColumn('SELECT extension FROM tbldomainpricing'))->toBe(['.nl'])
            ->and($db->fetchAssociative("SELECT packageid, domainstatus, billingcycle, amount, nextduedate FROM tblhosting WHERE username = 'meadow'"))->toBe(['packageid' => 1, 'domainstatus' => 'Suspended', 'billingcycle' => 'Quarterly', 'amount' => 270.0, 'nextduedate' => '2026-04-01'])
            ->and($db->fetchAssociative('SELECT domainstatus, billingcycle, amount, termination_date FROM tblhosting WHERE userid = 27'))->toBe(['domainstatus' => 'Terminated', 'billingcycle' => 'One Time', 'amount' => 60.0, 'termination_date' => '2026-02-01'])
            ->and($db->fetchAllAssociative('SELECT domain, userid, status, registrationperiod, recurringamount, nextduedate, donotrenew FROM tbldomains ORDER BY id'))->toBe([
                ['domain' => 'meadow.nl', 'userid' => 11, 'status' => 'Active', 'registrationperiod' => 2, 'recurringamount' => 30.0, 'nextduedate' => '2026-04-01', 'donotrenew' => 1],
                ['domain' => 'orchard.nl', 'userid' => 38, 'status' => 'Active', 'registrationperiod' => 1, 'recurringamount' => 0.0, 'nextduedate' => '2026-01-15', 'donotrenew' => 1],
            ]);

        expect($db->fetchAllAssociative('SELECT id, userid, status, subtotal, tax, total, taxrate, paymentmethod FROM tblinvoices ORDER BY id'))->toBe([
            ['id' => 71, 'userid' => 11, 'status' => 'Paid', 'subtotal' => 270.0, 'tax' => 56.7, 'total' => 326.7, 'taxrate' => 21.0, 'paymentmethod' => 'banktransfer'],
            ['id' => 72, 'userid' => 27, 'status' => 'Unpaid', 'subtotal' => 108.0, 'tax' => 9.72, 'total' => 117.72, 'taxrate' => 9.0, 'paymentmethod' => 'ideal'],
            ['id' => 75, 'userid' => 35, 'status' => 'Paid', 'subtotal' => 270.0, 'tax' => 56.7, 'total' => 326.7, 'taxrate' => 21.0, 'paymentmethod' => 'banktransfer'],
            ['id' => 77, 'userid' => 11, 'status' => 'Draft', 'subtotal' => 300.0, 'tax' => 0.0, 'total' => 300.0, 'taxrate' => 0.0, 'paymentmethod' => ''],
            ['id' => 78, 'userid' => 11, 'status' => 'Unpaid', 'subtotal' => 270.0, 'tax' => 0.0, 'total' => 270.0, 'taxrate' => 0.0, 'paymentmethod' => ''],
            ['id' => 79, 'userid' => 11, 'status' => 'Unpaid', 'subtotal' => 270.0, 'tax' => 0.0, 'total' => 270.0, 'taxrate' => 0.0, 'paymentmethod' => ''],
        ])->and($db->fetchOne('SELECT invoicenum FROM tblinvoices WHERE id = 77'))->toBe('')
            ->and($db->fetchAssociative('SELECT i.type, i.amount, i.taxed, h.username FROM tblinvoiceitems i JOIN tblhosting h ON h.id = i.relid WHERE i.invoiceid = 71'))->toBe(['type' => 'Hosting', 'amount' => 270.0, 'taxed' => 1, 'username' => 'meadow'])
            ->and($db->fetchAllAssociative('SELECT amount, type, relid FROM tblinvoiceitems WHERE invoiceid = 72 ORDER BY id'))->toBe([
                ['amount' => 90.0, 'type' => '', 'relid' => 0],
                ['amount' => 18.0, 'type' => '', 'relid' => 0],
            ])
            ->and($db->fetchAllAssociative('SELECT invoiceid, date, amountin, transid FROM tblaccounts ORDER BY invoiceid'))->toBe([
                ['invoiceid' => 71, 'date' => '2026-01-01', 'amountin' => 326.7, 'transid' => 'receipt-71'],
                ['invoiceid' => 72, 'date' => '2026-02-06', 'amountin' => 20.0, 'transid' => 'receipt-72'],
                ['invoiceid' => 75, 'date' => '2026-01-01', 'amountin' => 326.7, 'transid' => 'receipt-75'],
            ])
            ->and($db->fetchAssociative('SELECT note_type, custom_number, subtotal, total, taxrate, status FROM tblbillingnotes'))->toBe(['note_type' => 'credit', 'custom_number' => 'MV-0073', 'subtotal' => 10.0, 'total' => 12.1, 'taxrate' => 21.0, 'status' => 'Closed'])
            ->and($db->fetchFirstColumn('SELECT amount FROM tblbillingnoteitems ORDER BY id'))->toBe([13.45, -3.45])
            ->and($db->fetchAllAssociative('SELECT country, taxrate FROM tbltax ORDER BY taxrate'))->toBe([['country' => 'BE', 'taxrate' => 9.0], ['country' => 'NL', 'taxrate' => 21.0]])
            ->and($db->fetchOne("SELECT value FROM tblconfiguration WHERE setting = 'TaxEnabled'"))->toBeFalse();

        $warnings = Run::warnings($target);
        expect(implode("\n", $warnings))->toContain('default currency, EUR', 'Only the first was imported', 'Only the first membership was imported', 'its "w" price was skipped', 'MV-0072 is part paid', 'Tax stays switched off');
        expect(array_count_values($warnings)['1 HostFact domains have no subscription, so HostFact did not bill them: they were imported with automatic renewal off.'] ?? 0)->toBe(1);
        expect($db->fetchOne('SELECT email FROM tblclients WHERE id = 35'))->toBe('archived@example.test')
            ->and($db->fetchFirstColumn('SELECT id FROM tblbillingnotes'))->toBe([73])
            ->and(array_count_values($warnings)['HostFact debtor #36 was not found. Skipped 4 records for this debtor.'] ?? 0)->toBe(1);
        $generic = $db->fetchAssociative('SELECT id, type, paytype FROM tblproducts WHERE name = ?', ['HostFact subscription']);
        expect($generic)->toMatchArray(['type' => 'other', 'paytype' => 'recurring'])
            ->and($db->fetchAllAssociative('SELECT amount, notes FROM tblhosting WHERE packageid = ? ORDER BY amount', [$generic['id']]))->toBe([
                ['amount' => 15.0, 'notes' => ''],
                ['amount' => 20.0, 'notes' => ''],
                ['amount' => 121.0, 'notes' => 'Website maintenance'],
            ])
            ->and($db->fetchOne("SELECT COUNT(*) FROM tblpricing WHERE type = 'product' AND relid = ?", [$generic['id']]))->toBe(0);
        $genericHosting = $db->fetchAssociative('SELECT id, type, paytype FROM tblproducts WHERE name = ?', ['HostFact hosting']);
        expect($genericHosting)->toMatchArray(['type' => 'hostingaccount', 'paytype' => 'recurring'])
            ->and($db->fetchAllAssociative('SELECT userid, domainstatus, amount FROM tblhosting WHERE packageid = ? ORDER BY id', [$genericHosting['id']]))->toBe([
                ['userid' => 37, 'domainstatus' => 'Active', 'amount' => 165.0],
                ['userid' => 11, 'domainstatus' => 'Active', 'amount' => 175.0],
                ['userid' => 11, 'domainstatus' => 'Active', 'amount' => 165.0],
            ])
            ->and($db->fetchOne("SELECT COUNT(*) FROM tblpricing WHERE type = 'product' AND relid = ?", [$genericHosting['id']]))->toBe(0)
            ->and(array_count_values($warnings)['1 HostFact hosting accounts in status 1 have an active subscription: they were imported as active.'] ?? 0)->toBe(1)
            ->and(array_count_values($warnings)['Assigned 6 HostFact services without a suitable catalogue product to generic products.'] ?? 0)->toBe(1);
        $source->close();
    } finally {
        @unlink(Snapshot::path());
        @rmdir($dir);
        putenv($previousDir === false ? 'CLIENTLIX_BACKUP_DIR' : 'CLIENTLIX_BACKUP_DIR=' . $previousDir);
    }
});

test('HostFact warns about unsupported subscriptions and hosting errors', function (array $lists, array $warnings, array $hostingStatuses): void {
    $di = new Pimple\Container();
    $di['http_client'] = new MockHttpClient(function (string $method, string $url, array $options) use ($lists): MockResponse {
        parse_str($options['body'], $params);
        if ($params['action'] === 'show') {
            return new MockResponse('{"status":"success","debtor":{"Identifier":11,"DebtorCode":"D-11","Created":"2025-02-04 08:00:00"}}');
        }
        $key = $params['controller'] === 'subscription' ? 'subscriptions' : $params['controller'];
        $rows = $lists[$key] ?? [];

        return new MockResponse(json_encode(['status' => 'success', 'totalresults' => count($rows), $key => $rows], JSON_THROW_ON_ERROR));
    });
    $target = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $target->executeStatement('CREATE TABLE mod_clientlix_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $target->executeStatement('CREATE TABLE ' . Run::WARNINGS . ' (id INTEGER PRIMARY KEY, source TEXT, step TEXT, message TEXT, created_at TEXT)');
    $target->executeStatement('CREATE TABLE currency (code TEXT, format_pattern TEXT, fraction_digits INTEGER, is_default INTEGER)');
    $target->insert('currency', ['code' => 'EUR', 'is_default' => 1]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($target);
    $di['em'] = $em;

    $dir = sys_get_temp_dir() . '/cf-hostfact-warnings-test-' . getmypid();
    $previousDir = getenv('CLIENTLIX_BACKUP_DIR');
    putenv('CLIENTLIX_BACKUP_DIR=' . $dir);
    try {
        Snapshot::fetch($di, 'https://billing.example.test/', 'test-key');

        expect(array_slice(Run::warnings($target), 1))->toBe($warnings);
        $db = Snapshot::open();
        expect($db->fetchFirstColumn('SELECT domainstatus FROM tblhosting'))->toBe($hostingStatuses);
        $db->close();
    } finally {
        @unlink(Snapshot::path());
        @rmdir($dir);
        putenv($previousDir === false ? 'CLIENTLIX_BACKUP_DIR' : 'CLIENTLIX_BACKUP_DIR=' . $previousDir);
    }
})->with([
    'unsupported subscriptions' => [
        ['subscriptions' => [
            ['Identifier' => 51, 'PeriodicType' => 'ssl', 'Reference' => 41],
            ['Identifier' => 52, 'PeriodicType' => 'ssl', 'Reference' => 42],
        ]],
        ['2 HostFact subscriptions of type "ssl" were skipped.'],
        [],
    ],
    'hosting error' => [
        ['hosting' => [['Identifier' => 41, 'Debtor' => 11, 'Username' => 'meadow', 'Status' => 7]]],
        [
            'HostFact hosting account meadow had an error in HostFact: check it after the import.',
            'Assigned 1 HostFact services without a suitable catalogue product to generic products.',
        ],
        ['Pending'],
    ],
]);

test('HostFact retries the same list call after HTTP 503', function (): void {
    $requests = [];
    $di = new Pimple\Container();
    $di['http_client'] = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = [$method, $url, $options['body']];

        return count($requests) === 1
            ? new MockResponse('Unavailable', ['http_code' => 503])
            : new MockResponse('{"status":"success","debtors":[],"totalresults":0,"currentresults":0,"offset":0}');
    });

    expect((new Api($di, 'https://billing.example.test/', 'test-key'))->page('debtor'))->toBe([[], 0]);
    expect($requests)->toHaveCount(2)->and($requests[1])->toBe($requests[0]);
});

test('HostFact shows the first error message truncated and the connection hint', function (): void {
    $error = 'IP address refused. ' . str_repeat('x', 280);
    $di = new Pimple\Container();
    $di['http_client'] = new MockHttpClient(new MockResponse(json_encode(['status' => 'error', 'errors' => [$error . 'hidden tail', 'another error']], JSON_THROW_ON_ERROR)));

    expect(fn () => (new Api($di, 'https://billing.example.test', 'test-key'))->page('debtor'))
        ->toThrow(InformationException::class, $error . ' Check the URL, the API key');
});
