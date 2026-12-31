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
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\ServerTrim;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\PaylinkClient;

/**
 * The `vcc` resource: server-to-server charges with raw card data. Requires PCI
 * scope. Reached via {@see PaylinkClient::$vcc}.
 */
final class Vcc
{
    /** The fields a successful charge answer carries in its `data`. */
    private const CHARGE_FIELDS = ['invoice_id', 'invoice_number', 'amount', 'currency', 'paid_status'];

    public function __construct(
        private readonly Config $config,
        private readonly RequestExecutor $http,
    ) {}

    /**
     * Server-to-server card charge with raw card data
     * (`POST /api/v2/integration/vcc/charge`). Requires PCI scope to send PAN/CVV.
     *
     * A United States or Canadian billing address must carry its state and
     * postal code; the SDK throws {@see PaylinkValidationException} rather than
     * send a charge the issuer cannot verify.
     *
     * Pass `items` (1 to 50 saved products as `['productId' => ..., 'quantity' => ...]`)
     * instead of `price` and `product`; the products' currency is used, so
     * `currencyId` becomes optional (and a `currencyId` you send must be that
     * currency's id). As for any `vcc->charge`, no customer fees are added.
     *
     * A declined card throws {@see PaylinkApiException} (status 422) carrying the
     * gateway's reason. Treat a decline as an answer, not a failed attempt: many
     * are final, such as a card the issuer does not allow for this kind of
     * payment or one its own rules refuse. Retrying under a fresh
     * `$idempotencyKey` simply asks the issuer the same question again and opens
     * another invoice. Resend only what you genuinely believe could succeed, and
     * re-use the same `$idempotencyKey` to replay an earlier outcome rather than
     * charge twice.
     *
     * Not every 422 is a decline. When the bank never answered, or an earlier
     * attempt for the same card and amount is still unanswered, the call throws
     * {@see PaylinkChargeUnconfirmedException}: the card may already be charged,
     * so check your records or wait for the webhook before you charge again. A
     * repeated charge can also throw {@see PaylinkChargeAlreadySubmittedException}.
     * Neither is ever retried. A 2xx answer whose body is not a JSON object
     * holding a `data` object, says `success` false, or lacks one of `invoice_id`,
     * `invoice_number`, `amount`, `currency` and `paid_status` in `data`, or has an
     * `invoice_id` or `amount` that is not a whole number, throws
     * {@see PaylinkChargeUnconfirmedException} too, with the real status: the
     * outcome is unknown and the card may have been charged. So does a 202, which
     * the API never sends for a completed charge, even with every field in its body.
     *
     * The result's `amount` is the invoice total in hundredths of the currency's
     * major unit (the `price` you send times 100, or the total of the `items`),
     * for every currency. No customer fees are added to it.
     *
     * @param  array<string, mixed>  $params
     * @return array{invoiceId: int, invoiceNumber: string, amount: int, currency: string, paidStatus: string}
     */
    public function charge(#[\SensitiveParameter] array $params, ?string $idempotencyKey = null): array
    {
        $this->assertParams($params);

        $spec = FieldOrders::vccCharge();
        $body = SignRequest::build($spec, $params, $this->config->publicToken, $this->config->hashToken());

        $reply = $this->http->answer(new RequestOptions(
            method: 'POST',
            path: $spec->path,
            body: $body,
            idempotencyKey: $idempotencyKey,
            envelope: true,
            acceptStatuses: [202],
            onMalformedSuccess: MalformedSuccess::ChargeUnconfirmed,
        ));

        $answer = is_array($reply->body) ? $reply->body : [];
        $data = isset($answer['data']) && is_array($answer['data']) ? $answer['data'] : [];

        $missing = $this->missingScalars($data, self::CHARGE_FIELDS);

        if ($reply->status === 202 || ($answer['success'] ?? null) !== true || $missing !== []) {
            $lacks = $missing === [] ? '' : ' (it lacks a usable ' . implode(', ', array_map(fn (string $field): string => "`{$field}`", $missing)) . ')';

            throw new PaylinkChargeUnconfirmedException(
                "The GetPayIn API answered {$reply->status} to a charge without completing it{$lacks}, so the outcome of the call is unknown and the charge may have gone through. Check your records or the webhook before you charge again.",
                $reply->status,
                null,
                $answer,
            );
        }

        return [
            'invoiceId' => (int) $data['invoice_id'],
            'invoiceNumber' => (string) $data['invoice_number'],
            'amount' => (int) $data['amount'],
            'currency' => (string) $data['currency'],
            'paidStatus' => (string) $data['paid_status'],
        ];
    }

    /**
     * The named fields of `$data` the SDK cannot read: absent, not a scalar, or an
     * `invoice_id` or `amount` that is not a whole number.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function missingScalars(array $data, array $fields): array
    {
        return ChargeFigures::unreadable($data, $fields);
    }

    /** A value GetPayIn reads as not sent: nothing, or text that is empty once trimmed. */
    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && ServerTrim::trim($value) === '');
    }

    /**
     * Refuse a charge GetPayIn would answer with a 422, naming the SDK field
     * that is wrong: `price` and `product` are refused next to `items`, and
     * `currencyId`, `price` and `product` are required without it.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws PaylinkValidationException
     */
    private function assertParams(array $params): void
    {
        if (($params['items'] ?? null) !== null) {
            foreach (['price', 'product'] as $field) {
                if (($params[$field] ?? null) !== null) {
                    throw new PaylinkValidationException("Do not send `{$field}` together with `items`.", $field);
                }
            }

            return;
        }

        foreach (['currencyId', 'price', 'product'] as $field) {
            if ($this->isBlank($params[$field] ?? null)) {
                throw new PaylinkValidationException("`{$field}` is required unless you pass `items`.", $field);
            }
        }
    }
}
