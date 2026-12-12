<?php

declare(strict_types=1);

use Tests\Support\StrictTemplateRenderer;

// Clientlix: the hosting usage page's widget slot renders whether or not the panel answered.
test('the hosting usage page gives a module its slot with the order id, also when the panel cannot be reached', function (array $usage): void {
    $client = new class($usage) {
        public function __construct(private readonly array $usage)
        {
        }

        public function servicehosting_usage(array $data): array
        {
            return $this->usage;
        }
    };
    $seen = [];
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Servicehosting/templates/client/mod_servicehosting_account_usage.html.twig', [
        'order_id' => 5,
        'client' => $client,
    ], widgets: static function (string $slot, array $context = []) use (&$seen): string {
        $seen[$slot] = $context['order_id'] ?? null;

        return '<div id="module-usage"></div>';
    });

    expect($seen)->toBe(['client.servicehosting.account.usage.after' => 5])
        ->and($html)->toContain('<div id="module-usage"></div>');
})->with([
    'panel unreachable' => [['error' => 'The panel could not be reached.']],
]);
