<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when a charge is answered with 422 "This charge was already submitted
 * with the same idempotency key." and no field errors. A first attempt under
 * this key was recorded, usually because an earlier attempt timed out or its
 * answer was lost. A `vcc->charge` sent without a key gets it too when it
 * repeats the same card, amount, currency and purpose, because GetPayIn treats
 * those repeats as the same charge. It is not a decline:
 * that attempt may still be running, or waiting for the payer, and may yet
 * succeed.
 *
 * Treat the outcome as unknown. Check the payment against your own records or
 * wait for its webhook before you charge again, and use a new key for a new
 * charge. The SDK never retries this answer.
 */
class PaylinkChargeAlreadySubmittedException extends PaylinkOutcomeUnknownException {}
