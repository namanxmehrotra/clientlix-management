<?php

declare(strict_types=1);

/**
 * Clientlix: the number series a site module may give its sites (Clientlix\NumberSeries): who is asked, what is
 * refused, and the counters the core issues the numbers from, on an in-memory SQLite copy of the tables.
 */

use Clientlix\NumberSeries;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;

function numberSeriesDb(): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    $db->executeStatement('CREATE TABLE invoice_number_counter (prefix TEXT PRIMARY KEY, next_nr INTEGER NOT NULL, updated_at TEXT NOT NULL)');
    $db->insert('client', ['id' => 5]);
    // Invoice 1 is on site B of the module "shop", invoice 2 on the primary site.
    $db->insert('invoice', ['id' => 1, 'client_id' => 5, 'site' => 'shop/b']);
    $db->insert('invoice', ['id' => 2, 'client_id' => 5]);

    return $db;
}

/** A container whose switched-on site module "shop" answers numberSeries() with `$answer` (or throws it). */
function numberSeriesDi(Connection $db, mixed $answer, bool $module = true): Pimple\Container
{
    $di = container();
    $di['dbal'] = $db;
    $shop = new class($answer) {
        /** @var list<string> */
        public array $asked = [];

        public function __construct(private readonly mixed $answer)
        {
        }

        public function numberSeries(string $key): mixed
        {
            $this->asked[] = $key;
            if ($this->answer instanceof Throwable) {
                throw $this->answer;
            }

            return $this->answer;
        }
    };
    $di['shop'] = $shop;
    $extension = Mockery::mock();
    $extension->shouldReceive('getCoreAndActiveModules')->andReturn($module ? ['shop'] : []);
    $system = Mockery::mock();
    $system->shouldReceive('getParamValue')->andReturnUsing(fn (string $param, mixed $default = null): mixed => ['invoice_series' => 'CF', 'invoice_series_paid' => 'CF-PAID', 'invoice_cn_series' => 'CN-'][$param] ?? $default);
    $di['mod_service'] = $di->protect(fn (string $name): object => ['extension' => $extension, 'shop' => $shop, 'system' => $system][$name]);
    $di['mod'] = $di->protect(function (string $name): object {
        $mod = Mockery::mock(Clientlix\Module::class);
        $mod->shouldReceive('hasManifest')->andReturn(true);
        $mod->shouldReceive('getManifest')->andReturn(['id' => $name, 'sites' => true]);
        $mod->shouldReceive('cannotRun')->andReturn(null);

        return $mod;
    });

    return $di;
}

function siteBSeries(string $invoice = 'B-'): NumberSeries
{
    return new NumberSeries(invoice: $invoice, invoiceNext: 7, paid: 'BP-', paidNext: 100, creditNote: 'BCN-', creditNoteNext: 1, quote: 'BQ-', quoteNext: 1);
}

test('without a site module, and on the primary site, nothing is asked and the core numbers as before', function (): void {
    $db = Mockery::mock(Connection::class);
    // Without a site module no row is read for its site.
    $db->shouldNotReceive('fetchOne', 'fetchAssociative', 'executeStatement');
    $none = numberSeriesDi($db, siteBSeries(), false);
    $primary = numberSeriesDi(numberSeriesDb(), siteBSeries());

    expect(NumberSeries::of($none, 'invoice', 1))->toBeNull()
        ->and($none['shop']->asked)->toBe([])
        // The primary site's records always keep the core's settings: the module is not asked.
        ->and(NumberSeries::of($primary, 'invoice', 2))->toBeNull()
        ->and($primary['shop']->asked)->toBe([]);
});

test('the site module of a record is asked with its own identifier of the site; null keeps the core\'s settings', function (): void {
    $di = numberSeriesDi(numberSeriesDb(), siteBSeries());
    $declines = numberSeriesDi(numberSeriesDb(), null);

    expect(NumberSeries::of($di, 'invoice', 1))->toEqual(siteBSeries())
        ->and($di['shop']->asked)->toBe(['b'])
        ->and(NumberSeries::of($declines, 'invoice', 1))->toBeNull();
});

// Each answer is made when its test runs, not when the file is read.
test('a series that could print another series\' number, or a module that fails, stops the numbering', function (Closure $answer, string $message): void {
    $di = numberSeriesDi(numberSeriesDb(), $answer());

    expect(fn () => NumberSeries::of($di, 'invoice', 1))->toThrow(Exception::class, $message);
})->with([
    'the core\'s invoice prefix' => [fn (): NumberSeries => siteBSeries('CF'), 'The number series of the site shop/b is not valid.'],
    'the core\'s paid prefix, in another case' => [fn (): NumberSeries => siteBSeries('cf-paid'), 'The number series of the site shop/b is not valid.'],
    'no prefix' => [fn (): NumberSeries => siteBSeries(''), 'The number series of the site shop/b is not valid.'],
    'a character a file name or search cannot keep' => [fn (): NumberSeries => siteBSeries('B/'), 'The number series of the site shop/b is not valid.'],
    'a last digit, which would print another prefix\'s numbers' => [fn (): NumberSeries => siteBSeries('B1'), 'The number series of the site shop/b is not valid.'],
    'a paid prefix of its own without its own next number' => [fn (): NumberSeries => new NumberSeries('B-', 7, 'BP-', null, 'BCN-', 1, 'BQ-', 1), 'The number series of the site shop/b is not valid.'],
    'a next number below 1' => [fn (): NumberSeries => new NumberSeries('B-', 0, 'BP-', null, 'BCN-', 1, 'BQ-', 1), 'The number series of the site shop/b is not valid.'],
    'not a series' => [fn (): array => ['prefix' => 'B-'], 'The number series of the site shop/b is not valid.'],
    'an exception' => [fn (): RuntimeException => new RuntimeException('settings unreadable'), 'settings unreadable'],
]);

test('a counter starts at the next number given, is raised to a higher one and never lowered, one counter per prefix', function (): void {
    $db = numberSeriesDb();
    $taken = [NumberSeries::take($db, 'B-', 7), NumberSeries::take($db, 'B-', 7), NumberSeries::take($db, 'B-', 20), NumberSeries::take($db, 'B-', 1), NumberSeries::take($db, 'C-', 1)];

    expect($taken)->toBe([7, 8, 20, 21, 1])
        ->and($db->fetchAllKeyValue('SELECT prefix, next_nr FROM invoice_number_counter ORDER BY prefix'))->toBe(['B-' => 22, 'C-' => 2]);
});

test('a number taken in a transaction that rolls back is given back', function (): void {
    $db = numberSeriesDb();
    NumberSeries::take($db, 'B-', 7);
    try {
        $db->transactional(function (Connection $db): void {
            NumberSeries::take($db, 'B-', 7);

            throw new RuntimeException('the document was not saved');
        });
    } catch (RuntimeException) {
    }

    expect(NumberSeries::take($db, 'B-', 7))->toBe(8);
});
