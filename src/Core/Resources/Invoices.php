<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Resources;

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Http\RequestOptions;
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\ServerTrim;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\PaylinkClient;

/**
 * The `invoices` resource: hosted-checkout creation. Reached via
 * {@see PaylinkClient::$invoices}.
 */
final class Invoices
{
    public function __construct(
        private readonly Config $config,
        private readonly RequestExecutor $http,
    ) {}

    /**
     * Create an invoice and return a temporary signed checkout URL
     * (`POST /api/v2/integration/init`). Redirect the payer to `checkoutUrl`.
     *
     * Pass `customerId`, the `id` of a customer you saved with
     * `customers->create`, to make the payment that customer's: `firstName`,
     * `lastName` and `email` are then optional and the customer's own are used. A
     * blank `customerId` counts as not sent. Without one, the three are required.
     *
     * Pass `items`, 1 to 50 saved products as `['productId' => ..., 'quantity' => ...]`
     * (a whole quantity from 1 to 10000), instead of `orderTitle`, `orderAmount`
     * and `currency`. The amount is the sum of price times quantity, in the
     * products' hundredths of the major unit, and the checkout title is built from the product
     * names. Every product must be priced in one currency, and a `currency` you
     * send must be that currency.
     *
     * A call GetPayIn would refuse for a missing or conflicting field throws
     * {@see PaylinkValidationException} first, naming the field.
     *
     * These are sent but not signed, so adopting them does not change the string
     * an existing integration signs:
     * - `paymentMode`, and `iframe` (`true` returns a checkout suitable for
     *   embedding).
     * - `installmentsEnabled` with `installments`, a whole number from 2 to 24, to
     *   offer the payment in installments.
     * - `tokenize` (`true`) to keep the payer's card as well as charging it: one
     *   checkout, one authorization, the same invoice webhooks. The payer ticks a
     *   "save my card" consent on the checkout; it governs the card, not the sale.
     *   The result then carries a `tokenizationId` and the card arrives on the
     *   `card_token.created` webhook. Refused with 403 when the account is not
     *   allowed to store cards. With `mode` `fields` the payer ticks no box of
     *   ours, so `tokenizationConsentText`, the exact wording you showed them (up
     *   to 2000 characters), is required.
     * - `mode`: `redirect` (the default) or `fields`, to collect the card on your
     *   own page; the result then also carries a `fields` block. `checkoutUrl`
     *   comes back either way and stays the fallback, because wallets are only
     *   available there. It needs a registered origin, and it moves you from PCI
     *   SAQ A to SAQ A-EP because your page owns the form.
     * - `externalReference`: your own id for the order, up to 255 characters. It
     *   comes back on every webhook and return link for the payment, inside their
     *   signatures. Store the `invoiceId` this call returns with your order, and
     *   check that a webhook or return link names it before you act on it. It is
     *   not a deduplication key: several payments may carry one reference.
     * - `returnState`: a value you choose, up to 128 letters, digits, `-` and `_`.
     *   It is returned unchanged as `state` on the return link, outside the
     *   signatures. It is your own check of the link: make it hard to guess and
     *   pass it as `expectedState` to `returnLinks->verify`. It is the one value the SDK never trims.
     *
     * @param  array<string, mixed>  $params
     * @return array{checkoutUrl: string, invoiceId: int, expiresAt: string, externalReference?: string, tokenizationId?: string, fields?: array{clientToken: string, sdkUrl: string, origin: string, expiresAt: string}}
     */
    public function create(array $params, ?string $idempotencyKey = null): array
    {
        $this->assertParams($params);

        $spec = FieldOrders::invoiceCreate();
        $body = SignRequest::build($spec, $params, $this->config->publicToken, $this->config->hashToken());

        $data = $this->http->object(new RequestOptions(
            method: 'POST',
            path: $spec->path,
            body: $body,
            idempotencyKey: $spec->idempotent ? $idempotencyKey : null,
        ));

        $result = [
            'checkoutUrl' => (string) $data['checkout_url'],
            'invoiceId' => (int) $data['invoice_id'],
            'expiresAt' => (string) $data['expires_at'],
        ];

        if (isset($data['external_reference'])) {
            $result['externalReference'] = (string) $data['external_reference'];
        }

        if (isset($data['tokenization_id'])) {
            $result['tokenizationId'] = (string) $data['tokenization_id'];
        }

        if (isset($data['fields']) && is_array($data['fields'])) {
            $result['fields'] = [
                'clientToken' => (string) $data['fields']['client_token'],
                'sdkUrl' => (string) $data['fields']['sdk_url'],
                'origin' => (string) $data['fields']['origin'],
                'expiresAt' => (string) $data['fields']['expires_at'],
            ];
        }

        return $result;
    }

    /** A value GetPayIn reads as not sent: nothing, or text that is empty once trimmed. */
    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && ServerTrim::trim($value) === '');
    }

    /**
     * Refuse a call GetPayIn would answer with a 422, naming the SDK field that
     * is wrong, before anything is signed or sent: the payer fields the call needs
     * when it names no customer, the order fields it needs without items and
     * refuses with them, installments, and the consent text hosted fields need to
     * keep a card.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws PaylinkValidationException
     */
    private function assertParams(array $params): void
    {
        if ($this->isBlank($params['customerId'] ?? null)) {
            foreach (['firstName', 'lastName', 'email'] as $field) {
                if ($this->isBlank($params[$field] ?? null)) {
                    throw new PaylinkValidationException("`{$field}` is required unless you pass a `customerId`.", $field);
                }
            }
        }

        if (($params['items'] ?? null) !== null) {
            foreach (['orderTitle', 'orderAmount'] as $field) {
                if (($params[$field] ?? null) !== null) {
                    throw new PaylinkValidationException("Do not send `{$field}` together with `items`.", $field);
                }
            }
        } else {
            foreach (['orderTitle', 'orderAmount', 'currency'] as $field) {
                if ($this->isBlank($params[$field] ?? null)) {
                    throw new PaylinkValidationException("`{$field}` is required unless you pass `items`.", $field);
                }
            }
        }

        $this->assertInstallments($params);

        if (($params['tokenize'] ?? null) === true && ($params['mode'] ?? null) === 'fields' && $this->isBlank($params['tokenizationConsentText'] ?? null)) {
            throw new PaylinkValidationException(
                'Saving a card with `mode` set to `fields` requires `tokenizationConsentText`: the exact wording the payer agreed to.',
                'tokenizationConsentText',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws PaylinkValidationException
     */
    private function assertInstallments(array $params): void
    {
        $installments = $params['installments'] ?? null;

        if (($params['installmentsEnabled'] ?? null) === true && $installments === null) {
            throw new PaylinkValidationException('`installments` is required when `installmentsEnabled` is true.', 'installments');
        }

        if ($installments !== null && (! is_int($installments) || $installments < 2 || $installments > 24)) {
            throw new PaylinkValidationException('`installments` must be a whole number from 2 to 24.', 'installments');
        }
    }
}
