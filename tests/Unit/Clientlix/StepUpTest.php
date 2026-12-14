<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #68): re-check before risky actions (Mod\Clientlix\StepUp), on an in-memory SQLite database.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Clientlix\StepUp;

function stepUpWorld(): Pimple\Container
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, pass TEXT)');
    $db->executeStatement('CREATE TABLE audit_log (id INTEGER PRIMARY KEY)');
    $db->insert('admin', ['id' => 3, 'pass' => password_hash('right horse battery', PASSWORD_DEFAULT)]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['session'] = new class {
        public array $data = ['admin' => ['id' => 3]];

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }

        public function set(string $key, mixed $value): void
        {
            $this->data[$key] = $value;
        }

        public function delete(string $key): void
        {
            unset($this->data[$key]);
        }
    };
    $limiter = Mockery::mock();
    $limiter->shouldReceive('consumeOrThrow')->andReturnNull();
    $di['rate_limiter'] = $limiter;
    $di['password'] = new class {
        public function verify(string $password, string $hash): bool
        {
            return password_verify($password, $hash);
        }
    };
    $di['logger'] = new Clientlix\Log();

    return $di;
}

test('risky admin calls need a recent confirmation; others and API keys do not', function (): void {
    $di = stepUpWorld();
    $staff = (object) ['id' => 3];

    expect(StepUp::needed('Invoice', 'gateway_update'))->toBeTrue()
        ->and(StepUp::needed('client', 'delete'))->toBeTrue()
        ->and(StepUp::needed('client', 'get_list'))->toBeFalse();

    try {
        StepUp::checkCall($di, $staff, 'invoice', 'refund');
        $refused = null;
    } catch (InformationException $e) {
        $refused = $e->getCode();
    }
    expect($refused)->toBe(StepUp::CODE);

    // An everyday call, and a call by another identity (an API key), go through.
    StepUp::checkCall($di, $staff, 'client', 'get_list');
    StepUp::checkCall($di, (object) ['id' => 9], 'invoice', 'refund');

    StepUp::grant($di);
    StepUp::checkCall($di, $staff, 'invoice', 'refund');
    expect(StepUp::granted($di))->toBeTrue();

    // The window ends.
    $di['session']->set(StepUp::KEY, time() - StepUp::WINDOW - 1);
    expect(StepUp::granted($di))->toBeFalse();
});

test('staff without the authenticator app confirm with their password', function (): void {
    $di = stepUpWorld();

    expect(StepUp::method($di, 3))->toBe('password')
        ->and(fn () => StepUp::confirm($di, 3, ['password' => 'wrong'], '203.0.113.5'))->toThrow(InformationException::class, 'The password is not correct.')
        ->and(StepUp::granted($di))->toBeFalse()
        ->and(StepUp::confirm($di, 3, ['password' => 'right horse battery'], '203.0.113.5'))->toBeTrue()
        ->and(StepUp::granted($di))->toBeTrue();
});
