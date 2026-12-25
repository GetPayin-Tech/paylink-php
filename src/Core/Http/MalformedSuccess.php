<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Http;

/**
 * What a 2xx answer that is not a JSON object holding a `data` object turns
 * into, chosen by what the call may have done.
 *
 * - `Read` is a plain `PaylinkApiException` with the real status, for calls that
 *   change nothing. An envelope answer (a list) may hold a list in `data`.
 * - `OutcomeUnknown` is a `PaylinkOutcomeUnknownException`, for settle, void,
 *   reverse and refund.
 * - `ChargeUnconfirmed` is a `PaylinkChargeUnconfirmedException`, for a charge.
 * - `Lenient` accepts a body without `data` (the whole body is the answer) and
 *   refuses an answer that is not an array at all (a scalar, an empty body
 *   or text) as a plain `PaylinkApiException`. It accepts any decoded array, so a
 *   JSON list and a list in `data` pass.
 */
enum MalformedSuccess
{
    case Read;
    case OutcomeUnknown;
    case ChargeUnconfirmed;
    case Lenient;
}
