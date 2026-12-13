<?php

declare(strict_types=1);

use Clientlix\Http\ApiResponseFactory;
use Clientlix\Security\RateLimitException;
use Clientlix\Security\RateLimitResult;
use Symfony\Component\HttpFoundation\Response;

test('API response factory creates the standard success envelope', function (): void {
    $response = (new ApiResponseFactory())->create(['id' => 42]);

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($response->headers->hasCacheControlDirective('no-cache'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('must-revalidate'))->toBeTrue()
        ->and($response->headers->get('Expires'))->toBe('Mon, 26 Jul 1997 05:00:00 GMT')
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => ['id' => 42],
            'error' => null,
        ]);
});

test('API response factory maps authentication errors to unauthorized responses', function (): void {
    $response = (new ApiResponseFactory())->create(null, new Clientlix\Exception('Authentication Failed', null, 201));

    expect($response->getStatusCode())->toBe(Response::HTTP_UNAUTHORIZED)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => null,
            'error' => [
                'message' => 'Authentication Failed',
                'code' => 201,
                'help_url' => 'https://clientlix.medialix.in/e/0201',
            ],
        ]);
});

test('API response factory preserves legacy ok status for unmapped application errors', function (): void {
    $response = (new ApiResponseFactory())->create(null, new Clientlix\Exception('Unexpected API error', null, 9999));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK);
});

test('API response factory adds retry after header for rate limit errors', function (): void {
    $retryAfter = new DateTimeImmutable('+60 seconds');
    $exception = new RateLimitException(new RateLimitResult('api_guest', true, 10, 0, $retryAfter));

    $response = (new ApiResponseFactory())->create(null, $exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_TOO_MANY_REQUESTS)
        ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});

test('API response factory does not crash on non-integer exception codes', function (): void {
    // PDOException (and other libraries) can carry a string SQLSTATE code instead of an int.
    $exception = new class('Table does not exist') extends PDOException {
        public function __construct(string $message)
        {
            parent::__construct($message);
            $this->code = '42S02';
        }
    };

    $response = (new ApiResponseFactory())->create(null, $exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => null,
            'error' => [
                'message' => 'Table does not exist',
                'code' => '42S02',
            ],
        ]);
});

test('API response factory maps numeric string exception codes like their integer equivalents', function (): void {
    $exception = new class('Forbidden') extends Exception {
        public function __construct(string $message)
        {
            parent::__construct($message);
            $this->code = '403';
        }
    };

    $response = (new ApiResponseFactory())->create(null, $exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
});

test('API response factory substitutes invalid UTF-8 instead of failing to encode the response', function (): void {
    // An invalid two-byte UTF-8 sequence, e.g. from a mis-encoded form field or a third-party API response.
    $response = (new ApiResponseFactory())->create(['name' => "Caf\xE9"]);

    expect($response->getStatusCode())->toBe(Response::HTTP_OK);

    $decoded = json_decode((string) $response->getContent(), true);
    expect($decoded['error'])->toBeNull()
        ->and($decoded['result']['name'])->toContain('Caf');
});

test('core, server and domain errors link to their help page; other codes do not (Phase 8, #195)', function (): void {
    $error = static fn (mixed $code): array => json_decode((string) (new ApiResponseFactory())->create(null, new Clientlix\Exception('Failed', null, (int) $code))->getContent(), true)['error'];

    expect($error(2001)['help_url'])->toBe('https://clientlix.medialix.in/e/2001')
        ->and($error(3001)['help_url'])->toBe('https://clientlix.medialix.in/e/3001')
        ->and($error(9999))->not->toHaveKey('help_url')
        ->and(Clientlix\ErrorCodes::area(403))->toBe('core')
        ->and(Clientlix\ErrorCodes::area('2001'))->toBe('server')
        ->and(Clientlix\ErrorCodes::area(3500))->toBe('domain')
        ->and(Clientlix\ErrorCodes::area('42S02'))->toBeNull()
        ->and(Clientlix\ErrorCodes::area(0))->toBeNull()
        ->and(Clientlix\ErrorCodes::label(87))->toBe('0087');
});
