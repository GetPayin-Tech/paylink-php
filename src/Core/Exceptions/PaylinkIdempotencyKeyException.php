<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when the API refuses the `Idempotency-Key` with 422 under
 * `idempotency_key`. Depending on the integration, a payment
 * (`invoices->create`, `cards->charge`, `vcc->charge`) answers a reused key with
 * a different request this way, where an older integration instead gets the
 * first payment back. Products and customers always refuse it. The same refusal
 * covers a key longer than 64 characters and a key whose record was deleted
 * since.
 *
 * `getMessage()` is GetPayIn's sentence about the key. Nothing was charged:
 * send a new key for a new request, or the same key with the same request to
 * read the first result again.
 */
class PaylinkIdempotencyKeyException extends PaylinkApiException {}
