<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when the API responds with a non-success envelope (`{ success: false }`)
 * or a non-2xx status. Carries the HTTP status, the server-provided field
 * `errors` (keyed by field), and the raw response body (decoded, or the raw text
 * if it was not valid JSON) for inspection.
 *
 * Use {@see isNotFound()} (404), {@see isIdempotencyConflict()} (409),
 * {@see isIdempotencyKeyRejected()} (422 under `idempotency_key`),
 * {@see isRateLimited()} (429), and {@see isForbidden()} (403, e.g. a product
 * such as card tokenization or recurring payments is not enabled) to branch on
 * the common cases without matching on status codes. Those statuses are also
 * thrown as {@see PaylinkNotFoundException}, {@see PaylinkConflictException} and
 * {@see PaylinkIdempotencyKeyException}, which are still `PaylinkApiException`s;
 * `getMessage()` always carries GetPayIn's own explanation.
 */
class PaylinkApiException extends PaylinkException
{
    /**
     * @param  array<string, mixed>|null  $errors
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?array $errors = null,
        public readonly mixed $raw = null,
        public readonly ?int $retryAfterMs = null,
    ) {
        parent::__construct($message);
    }

    /**
     * True when the API answered 409: a refund or recurring request that reused
     * a key or reference with different terms, or a delete refused because the
     * record is still in use. `getMessage()` says which.
     */
    public function isIdempotencyConflict(): bool
    {
        return $this->status === 409;
    }

    /** True when the API could not find what the request named (HTTP 404). */
    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    /**
     * True when the API refused the `Idempotency-Key` (HTTP 422 with an error
     * under `idempotency_key`): the key was already used for a different request,
     * it is longer than 64 characters, or the record it created was deleted
     * since. Send a new key for a new request.
     */
    public function isIdempotencyKeyRejected(): bool
    {
        return $this->status === 422 && $this->errors !== null && array_key_exists('idempotency_key', $this->errors);
    }

    /**
     * True when the request was rate limited (HTTP 429). Every v2 integration
     * route is rate limited server-side, so this is an expected condition under
     * burst traffic — check {@see $retryAfterMs} for the server's backoff hint.
     */
    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /**
     * True when the API forbade the request (HTTP 403) — typically because the
     * relevant product (e.g. card tokenization or recurring payments) is not
     * enabled for the integration's account.
     */
    public function isForbidden(): bool
    {
        return $this->status === 403;
    }
}
