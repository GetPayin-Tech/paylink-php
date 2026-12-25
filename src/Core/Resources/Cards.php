<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Resources;

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Http\RequestOptions;
use GetPayin\Paylink\Core\Internal\EndpointSpec;
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\PaylinkClient;

/**
 * The `cards` resource: open a hosted card tokenization, charge a stored token,
 * and revoke it. Reached via {@see PaylinkClient::$cards}.
 */
final class Cards
{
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
     * Charge a previously vaulted card (`POST /api/v2/integration/tokens/charge`).
     *
     * @param  array<string, mixed>  $params
     * @return array{invoiceId: int, invoiceNumber: string, amount: int, currency: string, paidStatus: string, cardToken: string}
     */
    public function charge(array $params, ?string $idempotencyKey = null): array
    {
        $data = $this->send(FieldOrders::cardCharge(), $params, $idempotencyKey);

        return [
            'invoiceId' => (int) $data['invoice_id'],
            'invoiceNumber' => (string) $data['invoice_number'],
            'amount' => (int) $data['amount'],
            'currency' => (string) $data['currency'],
            'paidStatus' => (string) $data['paid_status'],
            'cardToken' => (string) $data['card_token'],
        ];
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
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function send(EndpointSpec $spec, array $params, ?string $idempotencyKey): array
    {
        $body = SignRequest::build($spec, $params, $this->config->publicToken, $this->config->hashToken());

        return $this->http->object(new RequestOptions(
            method: 'POST',
            path: $spec->path,
            body: $body,
            idempotencyKey: $spec->idempotent ? $idempotencyKey : null,
        ));
    }
}
