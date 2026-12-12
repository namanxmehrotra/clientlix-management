<?php

declare(strict_types=1);

// Clientlix: the guest languages call takes the template's bool and the HTTP API's array.
test('guest languages accept an API array as well as a bool', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Extension\Api\Guest());

    expect($api->languages(['details' => '1']))->toBe(Clientlix\i18n::getLocales(true))
        ->and($api->languages(['foo' => 'bar']))->toBe(Clientlix\i18n::getLocales())
        ->and($api->languages(true))->toBe(Clientlix\i18n::getLocales(true));
});
