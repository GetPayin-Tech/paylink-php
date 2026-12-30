<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Laravel\LaravelHttpTransport;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as LaravelResponse;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

/**
 * Laravel's HTTP client throws its own `ConnectionException` on a timeout or a
 * network failure. The SDK retries only a {@see PaylinkConnectionException}, so
 * the adapter must convert it and keep the original as the previous exception.
 *
 * The test runs against stand-ins unless Laravel itself is installed, where the
 * stubs would clash with the real classes and the test is skipped.
 */
describe('the Laravel HTTP transport', function (): void {
    beforeEach(function (): void {
        if (class_exists(Facade::class)) {
            $this->markTestSkipped('Illuminate is installed: the stand-ins would clash with it.');
        }

        require_once __DIR__ . '/Support/IlluminateStubs.php';

        Http::$throw = null;
        Http::$reply = null;
        Http::$redirectsDisabled = false;
    });

    it('does not follow redirects', function (): void {
        Http::$reply = new LaravelResponse(302, '', ['Location' => ['https://other.test/']]);

        $response = (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000);

        expect(Http::$redirectsDisabled)->toBeTrue()
            ->and($response->status)->toBe(302);
    });

    it('names the scheme, host and path of the request in a connection error, not its query string', function (): void {
        $url = 'https://api.test/x?token=abc123&signature=def456';
        Http::$throw = new GuzzleRequestException("cURL error 28: Operation timed out for {$url}");

        try {
            (new LaravelHttpTransport)->send('GET', $url, [], null, 1000);
        } catch (PaylinkConnectionException $error) {
            expect($error->getMessage())->toContain('https://api.test/x')->toContain('Operation timed out')
                ->not->toContain('abc123')->not->toContain('def456')->not->toContain('?');

            return;
        }

        $this->fail('Expected a PaylinkConnectionException.');
    });

    it('turns a connection failure into a PaylinkConnectionException that keeps the cause', function (): void {
        try {
            (new LaravelHttpTransport)->send('GET', 'https://api.test/x', ['Accept' => 'application/json'], null, 1000);
        } catch (PaylinkConnectionException $error) {
            expect($error->getPrevious())->toBeInstanceOf(ConnectionException::class)
                ->and($error->getMessage())->toContain('https://api.test/x')->toContain('Operation timed out');

            return;
        }

        $this->fail('No PaylinkConnectionException was thrown.');
    });

    it('turns a Guzzle transfer failure after the request was sent into a PaylinkConnectionException', function (): void {
        Http::$throw = new GuzzleRequestException('cURL error 18: transfer closed with outstanding read data remaining');

        try {
            (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000);
        } catch (PaylinkConnectionException $error) {
            expect($error->getPrevious())->toBe(Http::$throw)
                ->and($error->getMessage())->toContain('cURL error 18');

            return;
        }

        $this->fail('No PaylinkConnectionException was thrown.');
    });

    it('turns a Laravel RequestException without a response into a PaylinkConnectionException', function (): void {
        Http::$throw = new RequestException;

        expect(fn () => (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000))
            ->toThrow(PaylinkConnectionException::class);
    });

    it('returns the response a Laravel RequestException carries', function (): void {
        Http::$throw = new RequestException(new LaravelResponse(502, '{"error":"bad gateway"}', ['Retry-After' => ['3']]));

        $response = (new LaravelHttpTransport)->send('POST', 'https://api.test/x', [], '{}', 1000);

        expect($response->status)->toBe(502)
            ->and($response->body)->toBe('{"error":"bad gateway"}')
            ->and($response->header('retry-after'))->toBe('3');
    });

    it('returns the response a Guzzle ClientException or ServerException carries', function (string $class, int $status): void {
        Http::$throw = new $class('error', null, new Psr7Response($status, '{"message":"no"}', ['Retry-After' => ['7']]));

        $response = (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000);

        expect($response->status)->toBe($status)
            ->and($response->body)->toBe('{"message":"no"}')
            ->and($response->header('retry-after'))->toBe('7');
    })->with([
        'a 404' => [ClientException::class, 404],
        'a 422' => [ClientException::class, 422],
        'a 503' => [ServerException::class, 503],
    ]);

    it('turns a plain Guzzle RequestException that holds a response into a connection error', function (int $status): void {
        Http::$throw = new GuzzleRequestException('cURL error 18: transfer closed', null, new Psr7Response($status, '{"succ'));

        try {
            (new LaravelHttpTransport)->send('POST', 'https://api.test/x', [], '{}', 1000);
        } catch (PaylinkConnectionException $error) {
            expect($error->getPrevious())->toBe(Http::$throw);

            return;
        }

        $this->fail('No PaylinkConnectionException was thrown.');
    })->with([200, 302, 422, 503]);

    it('turns a Laravel RequestException whose transfer reported a handler error into a connection error', function (): void {
        $response = new LaravelResponse(422, '{"succ');
        $response->transferStats = new TransferStats(18);
        Http::$throw = new RequestException($response);

        expect(fn () => (new LaravelHttpTransport)->send('POST', 'https://api.test/x', [], '{}', 1000))
            ->toThrow(PaylinkConnectionException::class);
    });

    it('returns the response of a Laravel RequestException whose transfer reported no error', function (string $keepsStatistics): void {
        $response = new LaravelResponse(422, '{"message":"no"}');
        $response->transferStats = match ($keepsStatistics) {
            'none' => null,
            'null' => new TransferStats,
            'zero' => new TransferStats(0),
        };
        Http::$throw = new RequestException($response);

        $answer = (new LaravelHttpTransport)->send('POST', 'https://api.test/x', [], '{}', 1000);

        expect($answer->status)->toBe(422)->and($answer->body)->toBe('{"message":"no"}');
    })->with([
        'no statistics' => ['none'],
        'null handler error' => ['null'],
        'clean cURL transfer, error number 0' => ['zero'],
    ]);

    it('lets an unrelated exception through unchanged', function (): void {
        Http::$throw = new LogicException('boom');

        expect(fn () => (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000))
            ->toThrow(LogicException::class, 'boom');
    });

    it('returns a normal response untouched', function (): void {
        Http::$reply = new LaravelResponse(200, '{"ok":true}', ['Content-Type' => ['application/json']]);

        $response = (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000);

        expect($response->status)->toBe(200)->and($response->header('content-type'))->toBe('application/json');
    });
});
