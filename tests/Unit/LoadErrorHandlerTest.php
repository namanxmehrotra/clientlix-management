<?php

declare(strict_types=1);

// PHP 8.6 deprecates calls the libraries make on every request (RedBean's is_integer()): no log line for those.
test('a library deprecation notice is not logged, one in Clientlix code is', function (): void {
    $vendor = implode(DIRECTORY_SEPARATOR, ['', 'site', 'vendor', 'gabordemooij', 'redbean', 'RPDO.php']);
    $own = implode(DIRECTORY_SEPARATOR, ['', 'site', 'modules', 'Invoice', 'Service.php']);

    expect(errorHandler(E_DEPRECATED, 'is_integer() is deprecated', $vendor, 1))->toBeTrue()
        ->and(errorHandler(E_DEPRECATED, 'x is deprecated', $own, 1))->toBeFalse()
        ->and(errorHandler(E_WARNING, 'Undefined array key', $vendor, 1))->toBeFalse();
});
