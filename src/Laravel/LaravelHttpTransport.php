<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Laravel;

use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Core\Http\Transport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * A {@see Transport} that routes requests through Laravel's HTTP client (the
 * `Http` facade / Guzzle) instead of the default cURL transport. Use it inside a
 * Laravel app to inherit the framework's connection pooling, global middleware,
 * and `Http::fake()` test helpers:
 *
 *   $paylink = new PaylinkClient(
 *       publicToken: config('services.paylink.public_token'),
 *       hashToken: config('services.paylink.hash_token'),
 *       transport: new LaravelHttpTransport(),
 *   );
 *
 * The core SDK does not depend on Laravel; this adapter is the opt-in bridge and
 * requires illuminate/http (already present in any Laravel app).
 *
 * A timeout or network failure surfaces as a {@see PaylinkConnectionException},
 * as with the cURL transport, so a retry-safe call is retried. The Laravel
 * exception is kept as its previous exception.
 */
final class LaravelHttpTransport implements Transport
{
    /**
     * @throws PaylinkConnectionException When the request produced no HTTP response.
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutMs): Response
    {
        $request = Http::withHeaders($headers)->timeout((int) max(1, ceil($timeoutMs / 1000)));

        if ($body !== null) {
            $request = $request->withBody($body, $headers['Content-Type'] ?? 'application/json');
        }

        try {
            $response = $request->send($method, $url);
        } catch (ConnectionException $error) {
            throw new PaylinkConnectionException("Request to {$url} failed: {$error->getMessage()}", 0, $error);
        }

        return new Response($response->status(), $response->body(), $this->normalizeHeaders($response->headers()));
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $values) {
            $normalized[strtolower($name)] = implode(', ', $values);
        }

        return $normalized;
    }
}
