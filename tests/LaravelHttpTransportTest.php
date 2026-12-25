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

    it('returns the response a Guzzle exception carries at status 400 or above', function (int $status): void {
        Http::$throw = new GuzzleRequestException('error', null, new Psr7Response($status, '{"message":"no"}', ['Retry-After' => ['7']]));

        $response = (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000);

        expect($response->status)->toBe($status)
            ->and($response->body)->toBe('{"message":"no"}')
            ->and($response->header('retry-after'))->toBe('7');
    })->with([404, 422, 503]);

    it('keeps a Guzzle exception whose response is below status 400 a connection error', function (): void {
        Http::$throw = new GuzzleRequestException('too many redirects', null, new Psr7Response(302));

        expect(fn () => (new LaravelHttpTransport)->send('GET', 'https://api.test/x', [], null, 1000))
            ->toThrow(PaylinkConnectionException::class);
    });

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
