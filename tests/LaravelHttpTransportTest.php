<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Laravel\LaravelHttpTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Facade;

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
});
