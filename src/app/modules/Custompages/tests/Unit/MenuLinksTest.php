<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 7, #396): Custompages\MenuLinks, staff's own client area menu links.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Custompages\MenuLinks;

function menuLinksDi(array $links): Pimple\Container
{
    $system = Mockery::mock();
    $system->allows('getParamValue')->with('custompages_menu_links', '[]')->andReturn(json_encode($links));
    $system->allows('setParamValue')->andReturn(true);
    $di = new Pimple\Container();
    $di['mod_service'] = $di->protect(fn (string $mod): object => $system);

    return $di;
}

test('site paths and http(s) addresses are accepted, anything else is refused', function (): void {
    expect(MenuLinks::cleanUrl('/page/about'))->toBe('/page/about')
        ->and(MenuLinks::cleanUrl(' https://medialix.in/blog '))->toBe('https://medialix.in/blog')
        ->and(MenuLinks::cleanUrl('http://example.com'))->toBe('http://example.com');
    foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.example', 'ftp://x.example', 'https://', 'page/about', '/a b', '/x"onmouseover', ''] as $bad) {
        expect(fn () => MenuLinks::cleanUrl($bad))->toThrow(InformationException::class);
    }
});

test('a link is cleaned: label trimmed, unknown place and audience fall back', function (): void {
    expect(MenuLinks::clean(['label' => '  <b>Blog</b>  ', 'url' => '/page/blog', 'place' => 'footer', 'audience' => 'admins', 'new_tab' => '1']))
        ->toBe(['label' => 'Blog', 'url' => '/page/blog', 'place' => 'side', 'audience' => 'all', 'new_tab' => true]);
    expect(fn () => MenuLinks::clean(['label' => '', 'url' => '/x']))->toThrow(InformationException::class);
    expect(fn () => MenuLinks::clean(['label' => str_repeat('a', 61), 'url' => '/x']))->toThrow(InformationException::class);
});

test('a visitor sees the links of the place and audience, site paths made absolute', function (): void {
    $di = menuLinksDi([
        ['label' => 'Blog', 'url' => 'https://medialix.in/blog', 'place' => 'top', 'audience' => 'all', 'new_tab' => true],
        ['label' => 'Pricing', 'url' => '/page/pricing', 'place' => 'side', 'audience' => 'guests'],
        ['label' => 'Status', 'url' => '/page/status', 'place' => 'side', 'audience' => 'clients'],
        ['label' => 'Bad', 'url' => 'javascript:alert(1)', 'place' => 'side', 'audience' => 'all'],
    ]);
    $top = MenuLinks::forViewer($di, 'top', false);
    expect($top)->toHaveCount(1)
        ->and($top[0]['external'])->toBeTrue()
        ->and($top[0]['url'])->toBe('https://medialix.in/blog');

    $guestSide = MenuLinks::forViewer($di, 'side', false);
    expect(array_column($guestSide, 'label'))->toBe(['Pricing'])
        ->and($guestSide[0]['url'])->toBe(rtrim(SYSTEM_URL, '/') . '/page/pricing');
    expect(array_column(MenuLinks::forViewer($di, 'side', true), 'label'))->toBe(['Status']);
});

test('saving refuses more than the maximum and names the bad row', function (): void {
    $di = menuLinksDi([]);
    expect(fn () => MenuLinks::save($di, array_fill(0, MenuLinks::MAX + 1, ['label' => 'x', 'url' => '/x'])))
        ->toThrow(InformationException::class);
    expect(fn () => MenuLinks::save($di, [['label' => 'Ok', 'url' => '/x'], ['label' => 'Bad', 'url' => 'javascript:x']]))
        ->toThrow(InformationException::class, 'Link 2:');
});
