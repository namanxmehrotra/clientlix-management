<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

// Clientlix: the staff product page's Configuration tab (mod_product_manage.html.twig).
test('the Configuration tab includes the product type\'s config section only while its module is on', function (bool $on): void {
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Product/templates/admin/mod_product_manage.html.twig', [
        'product' => new PermissiveStub(['id' => 4, 'type' => 'custom']),
        'guest' => new PermissiveStub(['extension_is_on' => $on]),
    ]);
    $pane = substr($html, (int) strpos($html, 'id="tab-config"'), 3000);

    // The custom type's config section (mod_servicecustom_config.html.twig) has the plugin field.
    expect($pane)->toContain('id="tab-config"')
        ->and(str_contains($pane, 'name="plugin"'))->toBe($on);
})->with([
    'module on' => [true],
    'module off' => [false],
]);

// Clientlix: the product page widget slots, as the client page has (admin.client.manage.tabs/panes).
test('the product page shows a module\'s tab and its content in its widget slots, and adds nothing without one', function (): void {
    $product = new PermissiveStub(['id' => 4, 'type' => 'custom']);
    $render = static fn (Closure $widgets): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Product/templates/admin/mod_product_manage.html.twig', [
        'product' => $product,
        'guest' => new PermissiveStub(['extension_is_on' => true]),
    ], widgets: $widgets);
    $slots = ['admin.product.manage.tabs' => '<li id="module-tab"></li>', 'admin.product.manage.panes' => '<div id="module-pane"></div>'];
    $seen = [];
    $html = $render(static function (string $slot, array $context = []) use ($slots, $product, &$seen): string {
        $seen[$slot] = ($context['product'] ?? null) === $product;

        return $slots[$slot] ?? '';
    });

    expect($seen)->toMatchArray(['admin.product.manage.tabs' => true, 'admin.product.manage.panes' => true])
        // The tab in the tab list, its content after the last core tab's content.
        ->and(strpos($html, 'id="module-tab"'))->toBeLessThan(strpos($html, 'class="tab-content'))
        ->and(strpos($html, 'id="tab-links"'))->toBeLessThan(strpos($html, 'id="module-pane"'))
        ->and(str_replace($slots, '', $html))->toBe($render(static fn (): string => ''));
});
