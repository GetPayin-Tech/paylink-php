<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Http;

use GetPayin\Paylink\Core\Exceptions\PaylinkChargeUnconfirmedException;

/**
 * Options for a single API request.
 *
 * - `method` is `GET`, `POST`, `PATCH` or `DELETE`.
 * - `path` begins with a slash, e.g. `/api/v2/integration/init`.
 * - `body` is the JSON body for POST and PATCH: wire fields, already trimmed and
 *   coerced; a list stays a list.
 * - `query` holds query parameters. GET and DELETE carry the token and
 *   signatures here, because those methods have no body.
 * - `idempotencyKey` is sent as the `Idempotency-Key` header when provided.
 * - `replaySafe` overrides the default replay-safety rule; set `true` for POSTs
 *   that are pure reads (check-status) so they can be retried.
 * - `envelope` resolves with the whole success envelope instead of its `data`,
 *   for answers that carry more beside it (a list's `meta`).
 * - `acceptStatuses` lists HTTP statuses, other than 2xx, whose body is an answer
 *   and not an error: it resolves with the whole body, unparsed into `data`. A
 *   charge that waits for the payer to authenticate answers 202 with
 *   `success: false`.
 * - `unconfirmedOnMalformedSuccess` is for a call that may have moved money: a 2xx
 *   answer whose body is not a JSON object (or, with `envelope`, has no `data`
 *   object) is thrown as a {@see PaylinkChargeUnconfirmedException} with the
 *   real status, since the outcome is unknown and the charge may have gone
 *   through.
 */
final class RequestOptions
{
    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>|null  $query
     * @param  array<int, int>  $acceptStatuses
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly ?array $body = null,
        public readonly ?array $query = null,
        public readonly ?string $idempotencyKey = null,
        public readonly ?bool $replaySafe = null,
        public readonly bool $envelope = false,
        public readonly array $acceptStatuses = [],
        public readonly bool $unconfirmedOnMalformedSuccess = false,
    ) {}
}
