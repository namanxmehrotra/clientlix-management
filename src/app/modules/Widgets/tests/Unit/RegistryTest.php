<?php

declare(strict_types=1);

use Clientlix\Interfaces\WidgetProviderInterface;
use Clientlix\Mod\Widgets\Service;

use function Tests\Helpers\container;

// Clientlix: a module's page sections (the product and order page slots) come only from switched-on modules.
test('the widget registry holds the slots of switched-on modules only, and a module that fails to load is left out', function (): void {
    $provider = new class implements WidgetProviderInterface {
        public function getWidgets(): array
        {
            return [['slot' => 'admin.product.manage.panes', 'template' => 'mod_example_pane']];
        }
    };
    $extension = Mockery::mock();
    // The installed (switched-on) modules: "switchedoff" is on disk with widgets but not in this list.
    $extension->shouldReceive('getCoreAndActiveModules')->andReturn(['example', 'broken']);
    $di = container();
    $di['mod_service'] = $di->protect(static fn (string $name): object => $extension);
    $asked = [];
    $di['mod'] = $di->protect(static function (string $name) use ($provider, &$asked): object {
        $asked[] = $name;
        $mod = Mockery::mock(Clientlix\Module::class);
        $mod->shouldReceive('hasService')->andReturn(true);
        $name === 'broken' ? $mod->shouldReceive('getService')->andThrow(new RuntimeException('cannot run'))
            : $mod->shouldReceive('getService')->andReturn($provider);

        return $mod;
    });
    $service = new Service();
    $service->setDi($di);

    expect($service->buildRegistry())->toBe(['admin.product.manage.panes' => [['module' => 'example', 'template' => 'mod_example_pane', 'priority' => 10]]])
        ->and($asked)->toBe(['example', 'broken']);
});
