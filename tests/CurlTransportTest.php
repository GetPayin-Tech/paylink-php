<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Http\CurlTransport;
use GetPayin\Paylink\Core\Http\RequestTarget;

describe('the cURL transport', function (): void {
    it('names the scheme, host and path of the request in a connection error, not its query string', function (): void {
        try {
            (new CurlTransport)->send('GET', 'http://127.0.0.1:1/records/list?token=abc123&signature=def456', [], null, 2000);
        } catch (PaylinkConnectionException $error) {
            expect($error->getMessage())->toContain('http://127.0.0.1:1/records/list')
                ->not->toContain('abc123')->not->toContain('def456')->not->toContain('?');

            return;
        }

        $this->fail('Expected a PaylinkConnectionException.');
    });
});

describe('the request target', function (): void {
    it('keeps the scheme, host, port and path only', function (string $url, string $expected): void {
        expect(RequestTarget::describe($url))->toBe($expected);
    })->with([
        'a query string' => ['https://api.test/x?a=1&b=2', 'https://api.test/x'],
        'a fragment' => ['https://api.test/x#top', 'https://api.test/x'],
        'a port' => ['http://api.test:8080/x?a=1', 'http://api.test:8080/x'],
        'user info' => ['https://user:pass@api.test/x', 'https://api.test/x'],
        'no path' => ['https://api.test?a=1', 'https://api.test'],
        'an address that cannot be read' => ['not an address', 'the request address'],
    ]);

    it('removes the query string of any address in a message', function (): void {
        $url = 'https://user:pw@API.test:443/x?a=1';
        $message = "failed for {$url} and for http://other.test/y?b=2#top done";

        expect(RequestTarget::scrub($message, $url))->toBe('failed for https://API.test:443/x and for http://other.test/y done');
    });

    it('replaces the full address in a message', function (): void {
        $url = 'https://api.test/x?a=1';

        expect(RequestTarget::scrub("failed for {$url} twice: {$url}", $url))->toBe('failed for https://api.test/x twice: https://api.test/x');
    });
});
