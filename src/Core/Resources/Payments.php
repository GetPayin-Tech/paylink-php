<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Resources;

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Exceptions\PaylinkOutcomeUnknownException;
use GetPayin\Paylink\Core\Http\MalformedSuccess;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Http\RequestOptions;
use GetPayin\Paylink\Core\Internal\EndpointSpec;
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\PaylinkClient;

/**
 * The `payments` resource: operations on an existing invoice: void, refund,
 * settle, reverse authorization, and check status. Reached via
 * {@see PaylinkClient::$payments}.
 */
final class Payments
{
    /** The fields every successful settle, void, reverse and refund answer carries in its `data`. `auth_code` and `refund_amount` are always sent but may be `null`. */
    private const PAYMENT_FIELDS = ['invoice_id', 'paid_status'];

    public function __construct(
        private readonly Config $config,
        private readonly RequestExecutor $http,
    ) {}

    /**
     * Void a paid invoice (`POST /api/integration/void`). Never retried: the API
     * does not read an `Idempotency-Key` here, so a replay could act twice. A 2xx
     * answer whose body is not a JSON object with its `data`, says `success`
     * false, or lacks `invoice_id` or `paid_status` in `data`, throws
     * {@see PaylinkOutcomeUnknownException} with the real status, and a
     * {@see PaylinkConnectionException} leaves the outcome unknown too: check with
     * {@see checkStatus()} before you void again.
     *
     * @param  array<string, mixed>  $params
     * @return array{invoiceId: int, paidStatus: string, authCode: string|null}
     */
    public function void(array $params): array
    {
        return $this->mapPayment($this->send(FieldOrders::paymentVoid(), $params));
    }

    /**
     * Refund a paid invoice, full or partial (`POST /api/integration/refund`).
     * Pass `$idempotencyKey` to make retries safe: the API honors it here, and
     * the same key with different terms is refused with 409. A 2xx answer whose
     * body is not a JSON object with its `data`, says `success` false, or lacks
     * `invoice_id` or `paid_status` in `data`, throws
     * {@see PaylinkOutcomeUnknownException} with the real status. Without a key a
     * {@see PaylinkConnectionException} leaves the outcome unknown: check with
     * {@see checkStatus()} before you refund again.
     *
     * `refundAmount` is the amount GetPayIn reports, in major units (`"10.5"`
     * is ten and a half), as text like the webhook's `refundAmount`. It is not
     * minor units, and it is not rounded.
     *
     * @param  array<string, mixed>  $params
     * @return array{invoiceId: int, paidStatus: string, authCode: string|null, refundAmount: string|null}
     */
    public function refund(array $params, ?string $idempotencyKey = null): array
    {
        $data = $this->send(FieldOrders::paymentRefund(), $params, $idempotencyKey);

        return [
            ...$this->mapPayment($data),
            'refundAmount' => is_scalar($data['refund_amount'] ?? null) ? (string) $data['refund_amount'] : null,
        ];
    }

    /**
     * Capture an authorized invoice (`POST /api/integration/settle`). Never
     * retried: the API does not read an `Idempotency-Key` here, so a replay after
     * a lost answer could capture twice. If the answer is lost, call
     * {@see checkStatus()} before you capture again. A 2xx answer whose body is
     * not a JSON object with its `data`, says `success` false, or lacks
     * `invoice_id` or `paid_status` in `data`, throws
     * {@see PaylinkOutcomeUnknownException} with the real status, and a
     * {@see PaylinkConnectionException} leaves the outcome unknown too.
     *
     * @param  array<string, mixed>  $params
     * @return array{invoiceId: int, paidStatus: string, authCode: string|null}
     */
    public function settle(array $params): array
    {
        return $this->mapPayment($this->send(FieldOrders::paymentSettle(), $params));
    }

    /**
     * Reverse an authorization hold (`POST /api/integration/reverse-authorization`).
     * Never retried: the API does not read an `Idempotency-Key` here. A 2xx answer
     * whose body is not a JSON object with its `data`, says `success` false, or
     * lacks `invoice_id` or `paid_status` in `data`, throws
     * {@see PaylinkOutcomeUnknownException} with the real status, and a
     * {@see PaylinkConnectionException} leaves the outcome unknown too.
     *
     * @param  array<string, mixed>  $params
     * @return array{invoiceId: int, paidStatus: string, authCode: string|null}
     */
    public function reverseAuthorization(array $params): array
    {
        return $this->mapPayment($this->send(FieldOrders::paymentReverseAuthorization(), $params));
    }

    /**
     * Query the current gateway status of an invoice
     * (`POST /api/integration/check-status`). This is a pure read despite being a
     * POST, so it is retried on transient failures. A 2xx answer whose body is not
     * a JSON object with its `data` throws a plain {@see PaylinkApiException}
     * with the real status.
     *
     * @param  array<string, mixed>  $params
     * @return array{invoiceId: int, paidStatus: string, authCode: string|null}
     */
    public function checkStatus(array $params): array
    {
        return $this->mapPayment($this->send(FieldOrders::paymentCheckStatus(), $params, replaySafe: true, onMalformedSuccess: MalformedSuccess::Read, requiredFields: []));
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $requiredFields
     * @return array<string, mixed>
     */
    private function send(EndpointSpec $spec, array $params, ?string $idempotencyKey = null, bool $replaySafe = false, MalformedSuccess $onMalformedSuccess = MalformedSuccess::OutcomeUnknown, array $requiredFields = self::PAYMENT_FIELDS): array
    {
        $body = SignRequest::build($spec, $params, $this->config->publicToken, $this->config->hashToken());

        return $this->http->object(new RequestOptions(
            method: 'POST',
            path: $spec->path,
            body: $body,
            idempotencyKey: $spec->idempotent ? $idempotencyKey : null,
            replaySafe: $replaySafe ?: null,
            onMalformedSuccess: $onMalformedSuccess,
            requiredFields: $requiredFields,
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{invoiceId: int, paidStatus: string, authCode: string|null}
     */
    private function mapPayment(array $data): array
    {
        return [
            'invoiceId' => (int) $data['invoice_id'],
            'paidStatus' => (string) $data['paid_status'],
            'authCode' => isset($data['auth_code']) ? (string) $data['auth_code'] : null,
        ];
    }
}
