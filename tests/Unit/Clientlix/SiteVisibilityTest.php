<?php

declare(strict_types=1);

/**
 * Clientlix: what a site offers clients and guests (Clientlix\Site::visible()), and the site a help desk's mail is
 * read on (Clientlix\Site::onHelpdesk()).
 */

use Clientlix\InformationException;
use Clientlix\Site;
use Symfony\Component\HttpFoundation\Request;

use function Tests\Helpers\container;
use function Tests\Helpers\offeringSite;

test('without a site module everything is offered and no module is asked', function (): void {
    $di = container();

    expect(Site::visible($di, 'product'))->toBeNull()
        ->and(Site::shows($di, 'currency', 'EUR'))->toBeTrue()
        ->and($di['logger']->calls)->toBe([]);
});

test('a site offers what its module lists: ids as numbers, currency codes; asked once per request for each resource', function (): void {
    $di = container();
    $di['request_cache'] = new ArrayObject();
    $shop = offeringSite($di, ['product' => [3, '7', 3], 'currency' => ['EUR'], 'helpdesk' => []]);

    expect(Site::visible($di, 'product'))->toBe([3, 7])
        ->and(Site::shows($di, 'product', 7))->toBeTrue()
        ->and(Site::shows($di, 'product', 4))->toBeFalse()
        ->and(Site::shows($di, 'currency', 'EUR'))->toBeTrue()
        ->and(Site::shows($di, 'currency', 'USD'))->toBeFalse()
        // An empty list offers none; a resource the module does not limit is all offered.
        ->and(Site::visible($di, 'helpdesk'))->toBe([])
        ->and(Site::visible($di, 'post'))->toBeNull()
        ->and($shop->asked)->toBe([['product', 'shop/b'], ['currency', 'shop/b'], ['helpdesk', 'shop/b'], ['post', 'shop/b']])
        // Another site asked by the caller (an invoice's) is asked for its own.
        ->and(Site::visible($di, 'product', Site::primary()))->toBe([3, 7])
        ->and($shop->asked[4])->toBe(['product', null]);
});

test('a module that fails or answers with anything but a list offers nothing on that site, logged', function (mixed $answer): void {
    $di = container();
    offeringSite($di, ['gateway' => $answer]);

    expect(Site::visible($di, 'gateway'))->toBe([])
        ->and(Site::shows($di, 'gateway', 1))->toBeFalse()
        ->and($di['logger']->calls[0]['params'][0])->toStartWith('The site b.example.test offers no gateway now:');
})->with([
    'a map' => [[1 => 2]],
    'a zero id' => [[0]],
    'a name' => [['Stripe']],
    'a number' => [5],
]);

test('a currency code that is not upper case offers no currency', function (): void {
    $di = container();
    offeringSite($di, ['currency' => ['eur']]);

    expect(Site::visible($di, 'currency'))->toBe([]);
});

test('staff pages and the admin API are never limited, and the module is not asked', function (string $path): void {
    $di = container();
    $shop = offeringSite($di, ['product' => [1]]);
    $di['request'] = Request::create('https://b.example.test' . $path);

    expect(Site::visible($di, 'product'))->toBeNull()
        ->and($shop->asked)->toBe([]);
})->with([(defined('ADMIN_PREFIX') ? rtrim((string) ADMIN_PREFIX, '/') : '/admin') . '/order', '/api/admin/product/get_list']);

test('a help desk\'s mail is read on the site its module names, with that site\'s stored key; none named: as it is', function (): void {
    $di = container();
    offeringSite($di, [], new Site('https://b.example.test/', 'b.example.test', 'b'));

    expect(Site::onHelpdesk($di, 4, static fn (): array => [Site::current($di)->key, Site::current($di)->host]))->toBe(['shop/b', 'b.example.test'])
        ->and(Site::current($di)->key)->toBe('shop/b');

    $none = container();
    offeringSite($none, []);
    $none['site'] = Site::primary();
    expect(Site::onHelpdesk($none, 4, static fn (): ?string => Site::current($none)->key))->toBeNull()
        // Without a site module the mail is read as before.
        ->and(Site::onHelpdesk(container(), 4, static fn (): string => 'read'))->toBe('read');
});

test('a help desk whose site is not served now keeps its mail: nothing is read', function (): void {
    $di = container();
    offeringSite($di, [], new Site('https://c.example.test/', 'c.example.test', 'c'));
    $read = false;

    expect(fn () => Site::onHelpdesk($di, 4, function () use (&$read): void {
        $read = true;
    }))->toThrow(InformationException::class, 'This site is not available.')
        ->and($read)->toBeFalse();
});
