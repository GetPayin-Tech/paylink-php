<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when a charge may have gone through and the answer does not say so.
 * `vcc->charge` throws it for a 422 `charge_unconfirmed` (`unconfirmed: true`):
 * the bank never answered, or an earlier attempt for the same card and amount is
 * still unanswered. `cards->charge`, `cards->completeAuthentication` and
 * `vcc->charge` throw it, with the real status, for a 2xx answer whose body is
 * not a JSON object with its `data` (a page from a proxy, `{}`, a list, no
 * `data`), that says `success` false, or, on `cards->completeAuthentication` and
 * `vcc->charge`, whose `data` lacks a field GetPayIn always sends.
 * `cards->charge` also throws it for a 200 or 201 whose `success` is not `true`,
 * for a completed answer missing (or holding null for) a charge field, and for
 * any 202 that is not a request to authenticate, since a completed charge is
 * only ever a 201. The card may
 * already have been charged. It is not a decline. It is a {@see PaylinkOutcomeUnknownException}, so one `catch` covers it and
 * {@see PaylinkChargeAlreadySubmittedException}.
 *
 * Treat the outcome as unknown. Check the payment against your own records or
 * wait for its webhook before you charge again. The SDK never retries this
 * answer.
 */
class PaylinkChargeUnconfirmedException extends PaylinkOutcomeUnknownException {}
