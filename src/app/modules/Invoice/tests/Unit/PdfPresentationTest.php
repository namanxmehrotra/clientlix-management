<?php

declare(strict_types=1);

use Clientlix\Mod\Invoice\PdfPresentation;
use Clientlix\Site;

test('PDF presentation asks on the document site and rejects a different site’s logo', function (): void {
    $di = Tests\Helpers\container();
    $site = new Site('https://a.example.test/', 'a.example.test', 'shop/a');
    $foreign = PdfPresentation::assetPrefix('shop/b') . '1111111111111111.png';
    $provider = new class($foreign) {
        public array $seen = [];

        public function __construct(private readonly string $foreign)
        {
        }

        public function pdfPresentation(Site $site, string $document, string $locale): ?array
        {
            $this->seen[] = [$site->key, $document, $locale];

            return match ($document) {
                'invoice' => null,
                'credit_note' => ['template' => 'default'],
                'quote' => ['logo' => $this->foreign],
                'statement' => ['template' => '../custom-invoice.twig'],
            };
        }
    };
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService([
        'extension' => new class {
            public function getCoreAndActiveModules(): array
            {
                return ['shop'];
            }
        },
        'shop' => $provider,
    ]));
    $module = Mockery::mock(Clientlix\Module::class);
    $module->shouldReceive('hasManifest')->andReturn(true);
    $module->shouldReceive('getManifest')->andReturn(['sites' => true]);
    $module->shouldReceive('cannotRun')->andReturn(null);
    $di['mod'] = $di->protect(static fn () => $module);

    Site::within($di, $site, function () use ($di): void {
        expect(PdfPresentation::resolve($di, 'invoice', 'en_US'))->toBe([])
            ->and(PdfPresentation::resolve($di, 'credit_note', 'fr_FR'))->toBe(['template' => 'default'])
            ->and(fn () => PdfPresentation::resolve($di, 'quote', 'de_DE'))->toThrow(UnexpectedValueException::class, 'PDF logo')
            ->and(fn () => PdfPresentation::resolve($di, 'statement', 'en_US'))->toThrow(UnexpectedValueException::class, 'PDF layout');
    });
    expect($provider->seen)->toBe([
        ['shop/a', 'invoice', 'en_US'], ['shop/a', 'credit_note', 'fr_FR'],
        ['shop/a', 'quote', 'de_DE'], ['shop/a', 'statement', 'en_US'],
    ]);
});
