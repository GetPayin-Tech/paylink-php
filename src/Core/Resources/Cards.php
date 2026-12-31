<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Resources;

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeAlreadySubmittedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeUnconfirmedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\MalformedSuccess;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Http\RequestOptions;
use GetPayin\Paylink\Core\Internal\ChargeFigures;
use GetPayin\Paylink\Core\Internal\EndpointSpec;
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\ServerTrim;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\PaylinkClient;

/**
 * The `cards` resource: open a hosted card tokenization, charge a stored token,
 * and revoke it. Reached via {@see PaylinkClient::$cards}.
 */
final class Cards
{
    /** The fields a completed charge answer carries in its `data`. */
    private const CHARGE_FIELDS = ['invoice_id', 'invoice_number', 'amount', 'currency', 'paid_status', 'card_token'];

    /** The fields a request to authenticate carries in its `data`. */
    private const STEP_UP_FIELDS = ['invoice_id', 'card_token', 'step_up_url', 'access_token', 'authentication_transaction_id'];

    public function __construct(
        private readonly Config $config,
        private readonly RequestExecutor $http,
    ) {}

    /**
     * Open a hosted card tokenization and return the address to send the payer to
     * (`POST /api/v2/integration/tokens/init`).
     *
     * No card data is sent to this call: the payer enters the card on GetPayIn's
     * checkout, which keeps your server out of card-data scope. The card is
     * authorized for one unit of currency to prove it is live and released at
     * once. You receive the reusable card token on the signed
     * `card_token.created` webhook (or `card_token.failed` when it could not be
     * stored), and charge it later with {@see charge()}.
     *
     * `currency` is the currency of the hold, in any case (it is sent upper-case).
     * Pass `externalReference` to make a retry safe: the same reference returns
     * the run already opened, or the card it produced. The call carries no
     * `Idempotency-Key`, so the SDK does not retry it on its own. Refused with 403
     * when card saving is not enabled for the account.
     *
     * Take the card from the webhook. The same token also arrives on the return
     * link so you can show the result at once, but that copy is not signed: never
     * save a card from it alone. `verificationAmount` is in minor units.
     *
     * @param  array<string, mixed>  $params
     * @return array{tokenizationId: string, tokenizationUrl: string, verificationAmount: int, verificationCurrency: string, externalReference: string|null, status: string, cardToken: string|null, expiresAt: string}
     */
    public function createTokenization(array $params): array
    {
        $data = $this->send(FieldOrders::tokenizationCreate(), $params, null);

        return [
            'tokenizationId' => (string) $data['tokenization_id'],
            'tokenizationUrl' => (string) $data['tokenization_url'],
            'verificationAmount' => (int) $data['verification_amount'],
            'verificationCurrency' => (string) $data['verification_currency'],
            'externalReference' => isset($data['external_reference']) ? (string) $data['external_reference'] : null,
            'status' => (string) $data['status'],
            'cardToken' => isset($data['card_token']) ? (string) $data['card_token'] : null,
            'expiresAt' => (string) $data['expires_at'],
        ];
    }

    /**
     * Charge a previously saved card (`POST /api/v2/integration/tokens/charge`).
     *
     * Pass `items` (1 to 50 saved products as `['productId' => ..., 'quantity' => ...]`)
     * instead of `price`, `product` and `currency`: the amount is the sum of price
     * times quantity, the products' currency is used, and a `currency` you send
     * must be that currency. `firstName`, `lastName` and the billing address are
     * optional: left out, the charge uses the customer stored with the card. When
     * you send a `country`, a United States or Canadian one still needs its state
     * and postal code.
     *
     * Pass `cvv` (3 or 4 digits, for a charge the payer is present for; sent to
     * the gateway for this one charge and never stored), `customerIp`, `userAgent`
     * and `deviceFingerprintId` when the payer is present, for the gateway's
     * checks. Send the payer's own device, not your server's.
     *
     * To ask for 3-D Secure, run the flow below. A charge that sends no
     * authentication fields never resolves to an authentication step.
     *
     * 1. Call {@see setupAuthentication()}, and load its `deviceDataCollectionUrl`
     *    in the payer's browser with its `accessToken`.
     * 2. Call `charge` with `authenticationReferenceId` set to the `referenceId`
     *    and `authenticationReturnUrl` set to where the issuer returns the payer.
     *    `authenticationChallenge` is `preference` to ask the issuer to challenge
     *    the payer or `mandate` to require it; the issuer may still decide
     *    otherwise.
     * 3. If the answer has `requiresAuthentication` true, show the payer the
     *    issuer's page: post `accessToken` to `stepUpUrl`. Nothing was charged and
     *    nothing was declined. This answer is returned, not thrown, although the
     *    API sends it as HTTP 202 with `success` false.
     * 4. When the payer returns, call {@see completeAuthentication()} with the
     *    `invoiceId` and `authenticationTransactionId` of that answer.
     *
     * A declined charge, including a failed authentication, throws
     * {@see PaylinkApiException} with status 422 and the gateway's reason in the
     * message (`raw['reason_code']` has its code). It has no invoice id; do not
     * retry it as if it were a transient failure.
     *
     * A 2xx answer whose body is not a JSON object with its `data` throws
     * {@see PaylinkChargeUnconfirmedException} with the real status: the outcome
     * is unknown and the charge may have gone through, so check your records or
     * the webhook before you charge again. It is never retried. So is a 2xx
     * answer whose `success` is not `true`, whose `data` is empty, a list or
     * missing a field of a charge answer, or whose `amount` or `invoice_id` is not
     * a whole number, or that asks for authentication without its step-up
     * details (its `invoice_id` a whole number too). A completed charge arrives as HTTP 201; a 202
     * is only ever the request to authenticate, which is returned, so any other
     * 202 throws, even one that carries the fields of a paid charge.
     *
     * A repeat of a charge whose first attempt was recorded throws
     * {@see PaylinkChargeAlreadySubmittedException}: treat the outcome as unknown
     * and check your records or the webhook before you charge again.
     *
     * In a completed result, `amount` is the invoice total in hundredths of the
     * currency's major unit (the `price` you send times 100, or the total of the
     * `items`), for every currency, and it includes any fees your account passes
     * on to the customer.
     *
     * @param  array<string, mixed>  $params
     * @return array{requiresAuthentication: false, invoiceId: int, invoiceNumber: string, amount: int, currency: string, paidStatus: string, cardToken: string}|array{requiresAuthentication: true, invoiceId: int, cardToken: string, stepUpUrl: string, accessToken: string, authenticationTransactionId: string, message: string|null}
     */
    public function charge(#[\SensitiveParameter] array $params, ?string $idempotencyKey = null): array
    {
        $this->assertChargeParams($params);

        $spec = FieldOrders::cardCharge();
        $reply = $this->http->answer(new RequestOptions(
            method: 'POST',
            path: $spec->path,
            body: SignRequest::build($spec, $params, $this->config->publicToken, $this->config->hashToken()),
            idempotencyKey: $spec->idempotent ? $idempotencyKey : null,
            envelope: true,
            acceptStatuses: [202],
            onMalformedSuccess: MalformedSuccess::ChargeUnconfirmed,
        ));

        $answer = is_array($reply->body) ? $reply->body : [];
        $data = isset($answer['data']) && is_array($answer['data']) && $answer['data'] !== [] && ! array_is_list($answer['data'])
            ? $answer['data']
            : null;

        if (($answer['status'] ?? null) === 'requires_authentication') {
            if ($reply->status !== 202 || ($answer['success'] ?? null) !== false) {
                throw $this->unconfirmedCharge($reply->status, $answer, 'asked for authentication in a form the API does not use');
            }

            return $this->toAuthenticationRequired($reply->status, $answer, $data);
        }

        if ($reply->status === 202) {
            throw $this->unconfirmedCharge($reply->status, $answer, 'was accepted but not completed, and did not ask for authentication');
        }

        if (($answer['success'] ?? null) !== true) {
            throw $this->unconfirmedCharge($reply->status, $answer, 'did not complete and did not ask for authentication');
        }

        if ($data === null) {
            throw $this->unconfirmedCharge($reply->status, $answer, 'came back without its details');
        }

        $this->assertReadable($reply->status, $answer, $data, self::CHARGE_FIELDS, 'came back without');

        return $this->toChargeResult($data);
    }

    /**
     * Begin 3-D Secure on a saved card
     * (`POST /api/v2/integration/tokens/authentication/setup`). Nothing is
     * charged. Load the returned `deviceDataCollectionUrl` in the payer's browser
     * with the `accessToken`, then pass `referenceId` as `authenticationReferenceId`
     * to {@see charge()}. `reference` is your own name for it in the gateway's
     * records; the card token is used when you send none. The call carries no
     * idempotency key and the SDK does not retry it.
     *
     * @param  array<string, mixed>  $params
     * @return array{cardToken: string, referenceId: string, accessToken: string, deviceDataCollectionUrl: string}
     */
    public function setupAuthentication(array $params): array
    {
        $data = $this->send(FieldOrders::cardAuthenticationSetup(), $params, null);

        return [
            'cardToken' => (string) $data['card_token'],
            'referenceId' => (string) $data['reference_id'],
            'accessToken' => (string) $data['access_token'],
            'deviceDataCollectionUrl' => (string) $data['device_data_collection_url'],
        ];
    }

    /**
     * Finish a charge the issuer paused for the payer
     * (`POST /api/v2/integration/tokens/authentication/complete`). Pass the
     * `cardToken`, `invoiceId` and `authenticationTransactionId` from the
     * authentication answer of {@see charge()} once the payer is back. A failed
     * authentication throws {@see PaylinkApiException} with status 422. A 202
     * is refused whatever its body holds: a completed result is never a 202. A 2xx
     * answer whose body is not a JSON object holding a `data` object, says
     * `success` false, or lacks one of `invoice_id`, `invoice_number`, `amount`,
     * `currency`, `paid_status` and `card_token` in `data`, or has an `invoice_id`
     * or `amount` that is not a whole number, throws
     * {@see PaylinkChargeUnconfirmedException} with the real status: the outcome
     * is unknown and the card may have been charged. The call carries no
     * idempotency key and the SDK does not retry it.
     *
     * The result's `amount` is the invoice total in hundredths of the currency's
     * major unit (the `price` you sent to {@see charge()} times 100, or the total
     * of the `items`), for every currency, and it includes any fees your account
     * passes on to the customer.
     *
     * @param  array<string, mixed>  $params
     * @return array{requiresAuthentication: false, invoiceId: int, invoiceNumber: string, amount: int, currency: string, paidStatus: string, cardToken: string}
     */
    public function completeAuthentication(array $params): array
    {
        return $this->toChargeResult($this->send(FieldOrders::cardAuthenticationComplete(), $params, null, true));
    }

    /**
     * Revoke a saved card token (`POST /api/v2/integration/tokens/revoke`).
     * Revoking twice has the same effect as once, but the call carries no
     * idempotency key and the SDK does not retry it.
     *
     * @param  array<string, mixed>  $params
     * @return array{message: string}
     */
    public function revoke(array $params): array
    {
        $data = $this->send(FieldOrders::cardRevoke(), $params, null);

        return ['message' => isset($data['message']) ? (string) $data['message'] : 'Token revoked.'];
    }

    /**
     * Send a signed call. A call that moves money (`$movesMoney`) completes only
     * as a 2xx other than 202: GetPayIn never answers 202 to it, so a 202 is
     * thrown as an unconfirmed charge even when its body carries every field.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function send(EndpointSpec $spec, array $params, ?string $idempotencyKey, bool $movesMoney = false): array
    {
        $options = new RequestOptions(
            method: 'POST',
            path: $spec->path,
            body: SignRequest::build($spec, $params, $this->config->publicToken, $this->config->hashToken()),
            idempotencyKey: $spec->idempotent ? $idempotencyKey : null,
            envelope: $movesMoney,
            acceptStatuses: $movesMoney ? [202] : [],
            onMalformedSuccess: $movesMoney ? MalformedSuccess::ChargeUnconfirmed : null,
        );

        if (! $movesMoney) {
            return $this->http->object($options);
        }

        $reply = $this->http->answer($options);

        $answer = is_array($reply->body) ? $reply->body : [];

        if ($reply->status === 202) {
            throw $this->unconfirmedCharge($reply->status, $answer, 'was accepted but not completed');
        }

        if (($answer['success'] ?? null) !== true) {
            throw $this->unconfirmedCharge($reply->status, $answer, 'did not say `success` true');
        }

        $data = isset($answer['data']) && is_array($answer['data']) ? $answer['data'] : [];

        $this->assertReadable($reply->status, $answer, $data, self::CHARGE_FIELDS, 'came back without');

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{requiresAuthentication: false, invoiceId: int, invoiceNumber: string, amount: int, currency: string, paidStatus: string, cardToken: string}
     */
    private function toChargeResult(array $data): array
    {
        return [
            'requiresAuthentication' => false,
            'invoiceId' => (int) $data['invoice_id'],
            'invoiceNumber' => (string) $data['invoice_number'],
            'amount' => (int) $data['amount'],
            'currency' => (string) $data['currency'],
            'paidStatus' => (string) $data['paid_status'],
            'cardToken' => (string) $data['card_token'],
        ];
    }

    /**
     * Throw the unconfirmed charge, naming each field of `$data` the SDK cannot
     * read: absent, not a scalar, or an `invoice_id` or `amount` that is not a
     * whole number.
     *
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     */
    private function assertReadable(int $status, array $answer, array $data, array $fields, string $lead): void
    {
        $missing = ChargeFigures::unreadable($data, $fields);

        if ($missing !== []) {
            throw $this->unconfirmedCharge($status, $answer, "{$lead} a usable " . implode(', ', array_map(fn (string $field): string => "`{$field}`", $missing)));
        }
    }

    /**
     * The error for a charge answer that is neither a result nor a usable request
     * to authenticate. The charge may have gone through, so it carries the real
     * status and says what the answer lacked. The SDK's wording always leads, so
     * the outcome is never described as known; GetPayIn's own message, when it
     * sent one, follows it.
     *
     * @param  array<string, mixed>  $answer
     */
    private function unconfirmedCharge(int $status, array $answer, string $lacked): PaylinkChargeUnconfirmedException
    {
        $message = "The charge answer ({$status}) {$lacked}, so the outcome is unknown and the charge may have gone through. Check your records or the webhook before you charge again.";

        if (is_string($answer['message'] ?? null) && $answer['message'] !== '') {
            $message .= " GetPayIn said: {$answer['message']}";
        }

        return new PaylinkChargeUnconfirmedException($message, $status, null, $answer);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>|null  $data
     * @return array{requiresAuthentication: true, invoiceId: int, cardToken: string, stepUpUrl: string, accessToken: string, authenticationTransactionId: string, message: string|null}
     */
    private function toAuthenticationRequired(int $status, array $answer, ?array $data): array
    {
        if ($data === null) {
            throw $this->unconfirmedCharge($status, $answer, 'asked for authentication but came back without its details');
        }

        $this->assertReadable($status, $answer, $data, self::STEP_UP_FIELDS, 'asked for authentication but came back without');

        return [
            'requiresAuthentication' => true,
            'invoiceId' => (int) $data['invoice_id'],
            'cardToken' => (string) $data['card_token'],
            'stepUpUrl' => (string) $data['step_up_url'],
            'accessToken' => (string) $data['access_token'],
            'authenticationTransactionId' => (string) $data['authentication_transaction_id'],
            'message' => isset($answer['message']) && is_string($answer['message']) ? $answer['message'] : null,
        ];
    }

    /** A value GetPayIn reads as not sent: nothing, or text that is empty once trimmed. */
    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && ServerTrim::trim($value) === '');
    }

    /**
     * Refuse a charge GetPayIn would answer with a 422, naming the SDK field
     * that is wrong: the price, product and currency a charge needs without
     * `items` and refuses with them, the two 3-D Secure fields that go together,
     * and a security code that is not 3 or 4 digits (the message never repeats the
     * code).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws PaylinkValidationException
     */
    private function assertChargeParams(array $params): void
    {
        if (($params['items'] ?? null) !== null) {
            foreach (['price', 'product'] as $field) {
                if (($params[$field] ?? null) !== null) {
                    throw new PaylinkValidationException("Do not send `{$field}` together with `items`.", $field);
                }
            }
        } else {
            foreach (['currency', 'price', 'product'] as $field) {
                if ($this->isBlank($params[$field] ?? null)) {
                    throw new PaylinkValidationException("`{$field}` is required unless you pass `items`.", $field);
                }
            }
        }

        $noReturnUrl = $this->isBlank($params['authenticationReturnUrl'] ?? null);
        $noReference = $this->isBlank($params['authenticationReferenceId'] ?? null);

        if ($noReturnUrl !== $noReference) {
            throw new PaylinkValidationException(
                '`authenticationReturnUrl` and `authenticationReferenceId` go together. Call `cards->setupAuthentication` first for the reference id.',
                $noReference ? 'authenticationReferenceId' : 'authenticationReturnUrl',
            );
        }

        $challenge = $params['authenticationChallenge'] ?? null;

        if ($challenge !== null && $challenge !== 'preference' && $challenge !== 'mandate') {
            throw new PaylinkValidationException("`authenticationChallenge` must be 'preference' or 'mandate'.", 'authenticationChallenge');
        }

        $cvv = $params['cvv'] ?? null;

        if (! $this->isBlank($cvv) && (! is_scalar($cvv) || preg_match('/^\d{3,4}\z/', ServerTrim::trim((string) $cvv)) !== 1)) {
            throw new PaylinkValidationException('`cvv` must be 3 or 4 digits.', 'cvv');
        }
    }
}
