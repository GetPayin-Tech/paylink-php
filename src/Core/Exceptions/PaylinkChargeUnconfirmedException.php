<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when `vcc->charge` is answered with 422 `charge_unconfirmed`
 * (`unconfirmed: true`). The bank never answered, or an earlier attempt for the
 * same card and amount is still unanswered, so the card may already have been
 * charged. It is not a decline.
 *
 * Treat the outcome as unknown. Check the payment against your own records or
 * wait for its webhook before you charge again. The SDK never retries this
 * answer.
 */
class PaylinkChargeUnconfirmedException extends PaylinkApiException {}
