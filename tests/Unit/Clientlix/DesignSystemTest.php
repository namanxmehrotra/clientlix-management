<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 9, #62): the shared design system. Every text and control colour pair of the palette meets
 * WCAG 2.1 AA in both modes, and both themes load the same system.
 */
$root = dirname(__DIR__, 3);

/** @return array<string, string> the hex values of one palette map ($clx-light or $clx-dark) in _tokens.scss */
function clxPalette(string $root, string $name): array
{
    $scss = (string) file_get_contents($root . '/frontend/styles/design-system/_tokens.scss');
    preg_match('/\$' . preg_quote($name, '/') . ':\s*\((.*?)\n\);/s', $scss, $block);
    preg_match_all('/^\s*"?([a-z0-9-]+)"?:\s*(#[0-9a-f]{6})\s*,/mi', $block[1] ?? '', $pairs, PREG_SET_ORDER);

    $out = [];
    foreach ($pairs as $pair) {
        $out[$pair[1]] = strtolower($pair[2]);
    }

    return $out;
}

function clxContrast(string $a, string $b): float
{
    $lum = static function (string $hex): float {
        $c = array_map(static function (string $part): float {
            $v = hexdec($part) / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    [$hi, $lo] = [max($lum($a), $lum($b)), min($lum($a), $lum($b))];

    return ($hi + 0.05) / ($lo + 0.05);
}

// [foreground, background, minimum]: text 4.5:1, control edges 3:1 (WCAG 1.4.3 and 1.4.11).
$pairs = [
    ['ink', 'bg', 4.5], ['ink', 'surface', 4.5], ['ink', 'surface-2', 4.5], ['ink', 'surface-3', 4.5],
    ['muted', 'bg', 4.5], ['muted', 'surface', 4.5], ['muted', 'surface-2', 4.5],
    ['link', 'surface', 4.5], ['link', 'bg', 4.5],
    ['brand-ink', 'brand', 4.5], ['brand-ink', 'brand-hover', 4.5], ['brand-ink', 'brand-active', 4.5],
    ['brand-soft-ink', 'brand-soft', 4.5],
    ['side-ink', 'side-bg', 4.5], ['side-muted', 'side-bg', 4.5], ['side-active-ink', 'side-active-bg', 4.5],
    ['ok', 'ok-soft', 4.5], ['warn', 'warn-soft', 4.5], ['bad', 'bad-soft', 4.5], ['info', 'info-soft', 4.5], ['violet', 'violet-soft', 4.5],
    ['line-strong', 'surface', 3.0],
];

test('every colour pair of the palette meets WCAG 2.1 AA', function (string $mode) use ($root, $pairs): void {
    $palette = clxPalette($root, $mode);
    expect(count($palette))->toBeGreaterThan(30);

    foreach ($pairs as [$fg, $bg, $min]) {
        expect($palette)->toHaveKeys([$fg, $bg]);
        $ratio = clxContrast($palette[$fg], $palette[$bg]);
        expect($ratio >= $min)->toBeTrue(sprintf('%s %s on %s %s: %.2f:1, needs %.1f:1 (%s)', $fg, $palette[$fg], $bg, $palette[$bg], $ratio, $min, $mode));
    }
})->with(['clx-light', 'clx-dark']);

test('the menus and buttons are neutral: warm greys, a charcoal primary button', function () use ($root): void {
    $light = clxPalette($root, 'clx-light');
    $dark = clxPalette($root, 'clx-dark');
    $grey = static function (string $hex): bool {
        [$r, $g, $b] = array_map('hexdec', str_split(substr($hex, 1), 2));

        return max($r, $g, $b) - min($r, $g, $b) <= 12;
    };

    expect($grey($light['side-bg']))->toBeTrue()
        ->and($grey($dark['side-bg']))->toBeTrue()
        ->and($grey($light['bg']))->toBeTrue()
        ->and($grey($dark['bg']))->toBeTrue()
        ->and($grey($light['brand']))->toBeTrue()
        ->and($grey($dark['brand']))->toBeTrue()
        ->and(\Clientlix\Mod\Clientlix\Branding::DEFAULT_COLOR)->toBe($light['brand']);
});

test('both themes load the shared design system', function () use ($root): void {
    $palisade = (string) file_get_contents($root . '/src/app/themes/palisade/assets-src/scss/palisade.scss');
    $adminBuild = (string) file_get_contents($root . '/src/app/themes/admin_default/esbuild.mts');

    expect($palisade)->toContain('@import "design-system/tokens";')
        ->toContain('@import "design-system/clientlix-ds";')
        ->and($adminBuild)->toContain("frontend/styles/design-system/clientlix-ds.scss");

    foreach (['layout_default', 'layout_login'] as $layout) {
        $twig = (string) file_get_contents($root . "/src/app/themes/admin_default/html_custom/{$layout}.html.twig");
        expect($twig)->toContain("'build/css/clientlix-ds.css' | asset_url")
            // The staff member's choice, else the device's colour mode.
            ->toContain("prefers-color-scheme: dark");
        // After the frame's own stylesheet, so the shared components set the look.
        expect(strpos($twig, 'clientlix-ds.css'))->toBeGreaterThan((int) strpos($twig, 'clientlix-admin.css'));
    }
});

test('the client area follows the visitor\'s device by default', function () use ($root): void {
    $example = json_decode((string) file_get_contents($root . '/src/app/themes/palisade/config/settings_data.json.example'), true);
    $init = (string) file_get_contents($root . '/src/app/themes/palisade/html/partials/theme_init.html.twig');

    expect($example['presets']['Default']['theme'])->toBe('auto')
        ->and($init)->toContain("settings.theme|default('auto')")
        ->toContain('prefers-color-scheme: dark');
});

test('the shared components use logical properties only, so they read right to left', function () use ($root): void {
    // Comments left out: they explain the rule in words.
    $ds = (string) preg_replace('#^\s*//.*$#m', '', (string) file_get_contents($root . '/frontend/styles/design-system/clientlix-ds.scss'));

    expect(preg_match('/\b(margin|padding|border)-(left|right)\b|\b(left|right)\s*:/', $ds))->toBe(0);
});
