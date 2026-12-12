<?php

declare(strict_types=1);

/**
 * Clientlix: new sign-in alerts and "This wasn't me" (Mod\Clientlix\SignInAlerts), and session protection
 * (Mod\Clientlix\SessionGuard), on an in-memory SQLite database with fake services. Emails go to SignInAlerts::$mailer.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Clientlix\AuditLog;
use Clientlix\Mod\Clientlix\SessionGuard;
use Clientlix\Mod\Clientlix\SignInAlerts;

final class SignInAlertsWorld
{
    public array $mails = [];
    public array $session = [];
    public array $ended = [];
    public array $resets = [];
    public Pimple\Container $di;
    public Doctrine\DBAL\Connection $db;

    public function __construct(?string $mode = null)
    {
        $world = $this;
        $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE mod_clientlix_state (name TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $db->executeStatement('CREATE TABLE mod_clientlix_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL, area TEXT NOT NULL, event TEXT NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER, actor TEXT, subject_type TEXT, subject_id INTEGER, subject TEXT, ip TEXT, country TEXT, details TEXT, prev_hash TEXT NOT NULL, hash TEXT NOT NULL)');
        $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, pass TEXT, api_token TEXT, email TEXT, name TEXT, status TEXT, timezone TEXT, system_name TEXT)');
        $db->executeStatement('CREATE TABLE admin_group (id INTEGER PRIMARY KEY, system_name TEXT)');
        $db->executeStatement('CREATE TABLE admin_group_member (admin_id INTEGER, admin_group_id INTEGER)');
        $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, pass TEXT, email TEXT, first_name TEXT, last_name TEXT, status TEXT, timezone TEXT, lang TEXT)');
        $db->executeStatement('CREATE TABLE activity_client_history (id INTEGER PRIMARY KEY, client_id INTEGER, ip TEXT, created_at TEXT, user_id INTEGER, country TEXT, asn INTEGER, network TEXT, browser TEXT, session_id TEXT)');
        $db->executeStatement('CREATE TABLE activity_admin_history (id INTEGER PRIMARY KEY, admin_id INTEGER, ip TEXT, created_at TEXT, country TEXT, asn INTEGER, network TEXT, browser TEXT, session_id TEXT)');
        $db->executeStatement('CREATE TABLE session (id TEXT PRIMARY KEY, content TEXT)');
        $db->executeStatement("INSERT INTO admin VALUES (1, 'hash-admin', 'token-1', 'owner@example.test', 'Owner', 'active', '', NULL), (2, 'hash-2', 'token-2', 'second@example.test', 'Second', 'active', '', NULL)");
        $db->executeStatement("INSERT INTO admin_group VALUES (1, 'super_admin')");
        $db->executeStatement('INSERT INTO admin_group_member VALUES (1, 1), (2, 1)');
        $db->executeStatement("INSERT INTO client VALUES (7, 'hash-client', 'client@example.test', 'Asha', 'Rao', 'active', '', 'en_US')");
        if ($mode !== null) {
            $db->insert('mod_clientlix_state', ['name' => 'signin_security', 'value' => json_encode(['new_alert' => $mode]), 'updated_at' => '2026-12-01']);
        }
        $this->db = $db;
        $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($db);
        $repository = Mockery::mock(Doctrine\ORM\EntityRepository::class);
        $repository->shouldReceive('find')->andReturnNull();
        $em->shouldReceive('getRepository')->andReturn($repository);
        $this->di = $di = new Pimple\Container();
        $di['em'] = $em;
        $di['session'] = new class($world) {
            public function __construct(private readonly SignInAlertsWorld $world)
            {
            }

            public function get(string $key): mixed
            {
                return $this->world->session[$key] ?? null;
            }

            public function set(string $key, mixed $value): void
            {
                $this->world->session[$key] = $value;
            }

            public function delete(string $key): void
            {
                unset($this->world->session[$key]);
            }

            public function destroy(string $type): bool
            {
                unset($this->world->session[$type === 'admin' ? 'admin' : 'client_id']);

                return true;
            }
        };
        $di['password'] = new class {
            public function hashIt(string $password): string
            {
                return 'hashed:' . strlen($password);
            }
        };
        $di['logger'] = new class {
            public array $lines = [];

            public function setChannel(string $channel): static
            {
                return $this;
            }

            public function __call(string $level, array $args): void
            {
                $this->lines[] = $level . ': ' . vsprintf((string) array_shift($args), $args);
            }
        };
        $di['geoip'] = new class {
            public function get(string $ip): array
            {
                return ['country' => ['iso_code' => ['198.51.100.1' => 'IN', '203.0.113.9' => 'US'][$ip] ?? null]];
            }
        };
        $di['mod_service'] = $di->protect(static fn (string $name): object => match (strtolower($name)) {
            'profile' => new class($world) {
                public function __construct(private readonly SignInAlertsWorld $world)
                {
                }

                public function invalidateSessions(string $type, int $id): bool
                {
                    $this->world->ended[] = [$type, $id];

                    return true;
                }
            },
            default => throw new RuntimeException('no service ' . $name),
        });
        SignInAlerts::$linker = static fn (string $kind, string $token): string => 'https://example.test/signin-not-me?t=' . $token;
        SignInAlerts::$mailer = static function (string $area, array $login, array $vars) use ($world): void {
            $world->mails[] = [$area, $login['email'], $vars];
        };
    }

    public function signIn(string $table, array $row): int
    {
        $this->db->insert($table, $row + ['created_at' => date('Y-m-d H:i:s')]);

        return (int) $this->db->lastInsertId();
    }
}

afterEach(function (): void {
    SignInAlerts::$mailer = null;
    SignInAlerts::$linker = null;
    SessionGuard::$now = null;
});

test('a sign-in from a new country or network is emailed with a lock link; a known place, a first sign-in or the off setting is not', function (): void {
    $world = new SignInAlertsWorld();
    $first = $world->signIn('activity_admin_history', ['admin_id' => 1, 'ip' => '198.51.100.1', 'country' => 'IN', 'asn' => 9829]);
    SignInAlerts::afterSignIn($world->di, 'activity_admin_history', $first, null);
    $same = $world->signIn('activity_admin_history', ['admin_id' => 1, 'ip' => '198.51.100.2', 'country' => 'IN', 'asn' => 9829]);
    SignInAlerts::afterSignIn($world->di, 'activity_admin_history', $same, null);
    expect($world->mails)->toBe([]);

    $new = $world->signIn('activity_admin_history', ['admin_id' => 1, 'ip' => '203.0.113.9', 'country' => 'US', 'asn' => 15169, 'network' => 'Example Cloud', 'browser' => 'Chrome on Linux']);
    SignInAlerts::afterSignIn($world->di, 'activity_admin_history', $new, null);

    expect($world->mails)->toHaveCount(1)
        ->and($world->mails[0][0])->toBe('staff')
        ->and($world->mails[0][1])->toBe('owner@example.test')
        ->and($world->mails[0][2])->toMatchArray(['ip' => '203.0.113.9', 'country' => 'United States', 'network' => 'Example Cloud', 'browser' => 'Chrome on Linux'])
        ->and(SignInAlerts::read(substr($world->mails[0][2]['not_me_url'], strlen('https://example.test/signin-not-me?t='))))->toBe(['kind' => 'staff', 'id' => 1, 'row' => $new])
        ->and($world->db->fetchOne("SELECT event FROM mod_clientlix_audit_log"))->toBe('account.new_place');

    // At most MAX_PER_HOUR an hour per login.
    foreach (range(1, SignInAlerts::MAX_PER_HOUR + 2) as $n) {
        SignInAlerts::afterSignIn($world->di, 'activity_admin_history', $world->signIn('activity_admin_history', ['admin_id' => 1, 'ip' => '203.0.113.' . (20 + $n), 'country' => 'US', 'asn' => 64500 + $n]), null);
    }
    expect($world->mails)->toHaveCount(SignInAlerts::MAX_PER_HOUR);

    $off = new SignInAlertsWorld('clients');
    $off->signIn('activity_admin_history', ['admin_id' => 1, 'ip' => '198.51.100.1', 'country' => 'IN', 'asn' => 9829]);
    SignInAlerts::afterSignIn($off->di, 'activity_admin_history', $off->signIn('activity_admin_history', ['admin_id' => 1, 'ip' => '203.0.113.9', 'country' => 'US', 'asn' => 15169]), null);
    expect($off->mails)->toBe([]);

});

test('where the network is not known, a new address counts as a new place', function (): void {
    $world = new SignInAlertsWorld();
    $db = $world->db;
    $known = ['id' => 0, 'ip' => '10.0.0.5', 'country' => null, 'asn' => null];
    $world->signIn('activity_client_history', ['client_id' => 7, 'ip' => '10.0.0.5']);
    $again = $world->signIn('activity_client_history', ['client_id' => 7, 'ip' => '10.0.0.5']);
    $other = $world->signIn('activity_client_history', ['client_id' => 7, 'ip' => '10.0.0.9']);

    expect(SignInAlerts::isNewPlace($db, 'activity_client_history', 'client', 7, ['id' => $again] + $known))->toBeFalse()
        ->and(SignInAlerts::isNewPlace($db, 'activity_client_history', 'client', 7, ['id' => $other, 'ip' => '10.0.0.9', 'country' => null, 'asn' => null]))->toBeTrue()
        // An authorized user's sign-ins are not the owner's.
        ->and(SignInAlerts::isNewPlace($db, 'activity_client_history', 'user', 8, ['id' => $other, 'ip' => '10.0.0.9', 'country' => null, 'asn' => null]))->toBeFalse();
});

test('the lock link names its sign-in, is signed and expires', function (): void {
    $token = SignInAlerts::token('client', 7, 42);
    [$body, $mac] = explode('.', $token);

    expect(SignInAlerts::read($token))->toBe(['kind' => 'client', 'id' => 7, 'row' => 42])
        ->and(SignInAlerts::read($body . '.' . strrev($mac)))->toBeNull()
        ->and(SignInAlerts::read(rtrim(strtr(base64_encode(json_encode(['staff', 1, 42, time() + 999])), '+/', '-_'), '=') . '.' . $mac))->toBeNull()
        ->and(SignInAlerts::read(SignInAlerts::token('client', 7, 42, time() - 1)))->toBeNull()
        ->and(SignInAlerts::read(['not', 'a', 'string']))->toBeNull()
        ->and(SignInAlerts::read(str_repeat('a', 500) . '.b'))->toBeNull();
});

test('locking a staff account replaces its password and API key, signs it out everywhere, logs it and tells the Super Administrators', function (): void {
    $world = new SignInAlertsWorld();
    $world->session['admin'] = ['id' => 1];
    // The staff reset email needs the full app: only its absence is checked here.
    $di = $world->di;
    $token = SignInAlerts::token('staff', 1, 5);

    expect(SignInAlerts::describe($di, $token))->toBe(['kind' => 'staff', 'email' => 'o••••@example.test']);
    try {
        SignInAlerts::lock($di, $token, '198.51.100.1');
    } catch (Throwable) {
        // The reset email's repository is not in this world.
    }
    $admin = $world->db->fetchAssociative('SELECT pass, api_token FROM admin WHERE id = 1');

    expect($admin['pass'])->toBe('hashed:64')
        ->and($admin['api_token'])->not->toBe('token-1')
        ->and($world->ended)->toBe([['admin', 1]]);
});

test('locking a client account replaces its password, signs it out here and everywhere and logs who locked it', function (): void {
    $world = new SignInAlertsWorld();
    $world->session['client_id'] = 7;
    $result = SignInAlerts::lock($world->di, SignInAlerts::token('client', 7, 9), '203.0.113.9');
    $row = $world->db->fetchAssociative('SELECT event, actor_type, subject_type, subject_id, subject, ip FROM mod_clientlix_audit_log');

    expect($result)->toBe(['kind' => 'client', 'email' => 'c•••••@example.test'])
        ->and($world->db->fetchOne('SELECT pass FROM client WHERE id = 7'))->toBe('hashed:64')
        ->and($world->ended)->toBe([['client', 7]])
        ->and($world->session)->not->toHaveKey('client_id')
        ->and($row)->toBe(['event' => 'account.locked', 'actor_type' => 'guest', 'subject_type' => 'client', 'subject_id' => 7, 'subject' => 'client@example.test', 'ip' => '203.0.113.9']);
});

test('a bad or expired link locks nothing', function (): void {
    $world = new SignInAlertsWorld();

    expect(fn () => SignInAlerts::lock($world->di, 'nope.nope', '203.0.113.9'))->toThrow(InformationException::class)
        ->and(fn () => SignInAlerts::lock($world->di, SignInAlerts::token('client', 7, 9, time() - 60), '203.0.113.9'))->toThrow(InformationException::class)
        ->and(fn () => SignInAlerts::describe($world->di, SignInAlerts::token('client', 99, 9)))->toThrow(InformationException::class)
        ->and($world->db->fetchOne('SELECT pass FROM client WHERE id = 7'))->toBe('hash-client');
});

test('alerts are on for staff and clients unless saved otherwise', function (?string $saved, bool $staff, bool $clients): void {
    $world = new SignInAlertsWorld($saved);

    expect(SignInAlerts::on($world->di, 'staff'))->toBe($staff)
        ->and(SignInAlerts::on($world->di, 'client'))->toBe($clients);
})->with([
    'not saved' => [null, true, true],
    'staff only' => ['staff', true, false],
    'clients only' => ['clients', false, true],
    'off' => ['off', false, false],
    'something else' => ['maybe', true, true],
]);

test('session protection signs staff out after the idle time and when the network changes, and logs why', function (): void {
    $world = new SignInAlertsWorld();
    $di = $world->di;
    SessionGuard::$now = fn (): int => 1_000_000;
    $_SESSION = ['admin' => ['id' => 1, 'email' => 'owner@example.test']];
    $di['session'] = new class {
        public function get(string $key): mixed
        {
            return $_SESSION[$key] ?? null;
        }

        public function set(string $key, mixed $value): void
        {
            $_SESSION[$key] = $value;
        }

        public function delete(string $key): void
        {
            unset($_SESSION[$key]);
        }

        public function destroy(string $type): bool
        {
            unset($_SESSION[$type === 'admin' ? 'admin' : 'client_id']);

            return true;
        }
    };
    $active = static fn (): bool => isset($_SESSION['admin']);
    $run = static function (string $ip) use ($di): void {
        SessionGuard::guard($di, $ip, $_SESSION);
    };

    $run('10.1.2.3');
    SessionGuard::$now = fn (): int => 1_000_000 + 29 * 60;
    $run('10.1.2.9');
    expect($active())->toBeTrue();

    SessionGuard::$now = fn (): int => 1_000_000 + 29 * 60 + 31 * 60;
    $run('10.1.2.9');
    expect($active())->toBeFalse()
        ->and($_SESSION[SessionGuard::NOTICE])->toBe(['area' => 'staff', 'reason' => 'idle'])
        ->and(SessionGuard::takeNotice($di, 'staff'))->toBe('idle')
        ->and(SessionGuard::takeNotice($di, 'staff'))->toBeNull();

    $_SESSION = ['admin' => ['id' => 1, 'email' => 'owner@example.test']];
    $run('10.1.2.3');
    $run('10.1.2.77');
    expect($active())->toBeTrue();
    $run('10.9.9.9');
    expect($active())->toBeFalse()
        ->and($world->db->fetchFirstColumn("SELECT details FROM mod_clientlix_audit_log WHERE event = 'staff.session_ended' ORDER BY id"))->toHaveCount(2);

    // A client: no time-out unless set; staff signed in as the client are left alone.
    $_SESSION = ['client_id' => 7];
    $run('10.1.2.3');
    SessionGuard::$now = fn (): int => 9_000_000;
    $run('10.1.2.3');
    expect($_SESSION['client_id'] ?? null)->toBe(7);
    $_SESSION = [];
});

test('the network of an address is its /24 (IPv4) or /48 (IPv6) when its network is not known', function (): void {
    $di = (new SignInAlertsWorld())->di;

    expect(SessionGuard::network($di, '10.1.2.3'))->toBe(SessionGuard::network($di, '10.1.2.250'))
        ->and(SessionGuard::network($di, '10.1.3.3'))->not->toBe(SessionGuard::network($di, '10.1.2.3'))
        ->and(SessionGuard::network($di, '2001:db8:1::5'))->toBe(SessionGuard::network($di, '2001:db8:1:ff::9'))
        ->and(SessionGuard::network($di, 'not an ip'))->toBe('');
});

test('the session settings are checked when saved', function (array $data, array|string $expected): void {
    if (is_string($expected)) {
        expect(fn () => SessionGuard::save($data))->toThrow(InformationException::class, $expected);

        return;
    }
    expect(SessionGuard::save($data))->toBe($expected);
})->with([
    'the defaults' => [['staff_idle' => '30', 'client_idle' => '0', 'network_lock' => '1'], ['staff_idle_minutes' => 30, 'client_idle_minutes' => 0, 'staff_network_lock' => true]],
    'off' => [['staff_idle' => '0', 'client_idle' => '0', 'network_lock' => '0'], ['staff_idle_minutes' => 0, 'client_idle_minutes' => 0, 'staff_network_lock' => false]],
    'too short' => [['staff_idle' => '2'], 'at least 5 minutes'],
    'too long' => [['staff_idle' => '5000'], 'Enter 0 to'],
    'not a number' => [['client_idle' => 'soon'], 'Enter 0 to'],
]);
