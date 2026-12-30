<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when a call that may have moved money ended in an answer that does not
 * say whether it did. The family has two members: {@see PaylinkChargeUnconfirmedException}
 * for a charge, and {@see PaylinkChargeAlreadySubmittedException} for a charge
 * repeated under a key whose first attempt was recorded. A 2xx answer to
 * `payments->settle`, `void`, `reverseAuthorization` or `refund` whose body is
 * not a JSON object with its `data`, that says `success` false, or whose `data`
 * lacks `invoice_id` or `paid_status` is thrown as this class itself, with the
 * real status.
 *
 * Treat the outcome as unknown. Check the payment against your own records, with
 * `payments->checkStatus`, or wait for its webhook before you repeat the call.
 * The SDK never retries any of them.
 *
 * A {@see PaylinkConnectionException} on a call the SDK never retries (a bare
 * charge, settle, void or reverse, or any call sent without an idempotency key)
 * also leaves the outcome unknown: the request may have reached GetPayIn.
 */
class PaylinkOutcomeUnknownException extends PaylinkApiException {}
