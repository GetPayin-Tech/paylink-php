<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Laravel;

use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Core\Http\Transport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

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
 * A timeout, a refused connection or a connection lost before a response surfaces as a
 * {@see PaylinkConnectionException}, as with the cURL transport, so a retry-safe
 * call is retried. The original exception (Laravel's ConnectionException or a
 * Guzzle TransferException) is kept as its previous exception.
 *
 * A complete HTTP response that Laravel or Guzzle raised as an exception is
 * returned as a response, so its status is mapped as it is for the cURL
 * transport: Laravel's RequestException (12.25 and newer), which carries the
 * server's own status, and Guzzle's `BadResponseException` (`ClientException` or
 * `ServerException`), a 4xx or 5xx raised under `http_errors` on Laravel 12.24 and
 * older. A body cut off mid-transfer is a connection error, as it is for the
 * cURL transport: on Laravel 12.25 and newer the RequestException's response
 * reports a handler error in its transfer statistics, and on older versions
 * Guzzle raises a plain `RequestException`. A cut-off 2xx stays a
 * {@see ConnectionException}.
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
        } catch (Throwable $error) {
            $carried = $this->carriedResponse($error);

            if ($carried !== null) {
                return $carried;
            }

            if (! $this->isTransferFailure($error)) {
                throw $error;
            }

            throw new PaylinkConnectionException("Request to {$url} failed: {$error->getMessage()}", 0, $error);
        }

        return $this->toResponse($response);
    }

    /**
     * Whether the error is a transfer failure: Laravel's ConnectionException, any
     * Guzzle TransferException, or Laravel's RequestException (reached here only
     * when it carries no response). Class names are compared as strings so neither
     * library is a hard dependency.
     */
    private function isTransferFailure(Throwable $error): bool
    {
        return $error instanceof ConnectionException
            || is_a($error, 'GuzzleHttp\\Exception\\TransferException')
            || is_a($error, 'Illuminate\\Http\\Client\\RequestException');
    }

    /**
     * The HTTP response an exception carries, or null when it carries none that
     * counts. Laravel's RequestException holds a Laravel response. A Guzzle
     * exception holds a PSR-7 response and counts only at status 400 or above: a
     * redirect loop or any other exception with a lower status is a failure to
     * get a result, so it stays a connection error.
     */
    private function carriedResponse(Throwable $error): ?Response
    {
        if (is_a($error, 'Illuminate\\Http\\Client\\RequestException')) {
            $response = $error->response ?? null;

            return is_object($response) ? $this->toResponse($response) : null;
        }

        if (! is_a($error, 'GuzzleHttp\\Exception\\RequestException') || ! $error->hasResponse()) {
            return null;
        }

        $response = $error->getResponse();

        if ($response === null || $response->getStatusCode() < 400) {
            return null;
        }

        return new Response(
            $response->getStatusCode(),
            (string) $response->getBody(),
            $this->normalizeHeaders($response->getHeaders()),
        );
    }

    /**
     * @param  object  $response  A Laravel HTTP client response.
     */
    private function toResponse(object $response): Response
    {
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
