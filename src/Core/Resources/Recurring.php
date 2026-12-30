<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Resources;

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Http\RequestOptions;
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Core\SignatureContext;

/**
 * The `recurring` resource: create a mandate and manage its lifecycle — read
 * status, early payment, cancel, pause, and resume. Reached via
 * {@see PaylinkClient::$recurring}.
 */
final class Recurring
{
    public function __construct(
        private readonly Config $config,
        private readonly RequestExecutor $http,
    ) {}

    /**
     * Create a recurring mandate and return a checkout URL for the first (setup)
     * charge (`POST /api/v2/integration/recurring/init`). Pass `$idempotencyKey`
     * (or an `externalReference`) to make retries safe.
     *
     * @param  array<string, mixed>  $params
     * @return array{checkoutUrl: string, mandateId: string, invoiceId: int, expiresAt: string}
     */
    public function create(array $params, ?string $idempotencyKey = null): array
    {
        $spec = FieldOrders::recurringCreate();
        $body = SignRequest::build($spec, $params, $this->config->publicToken, $this->config->hashToken());

        $data = $this->http->object(new RequestOptions(
            method: 'POST',
            path: $spec->path,
            body: $body,
            idempotencyKey: $idempotencyKey,
        ));

        return [
            'checkoutUrl' => (string) $data['checkout_url'],
            'mandateId' => (string) $data['mandate_id'],
            'invoiceId' => (int) $data['invoice_id'],
            'expiresAt' => (string) $data['expires_at'],
        ];
    }

    /**
     * Query a mandate's status (`GET /api/v2/integration/recurring/{mandate}`).
     *
     * @return array{mandateId: string, status: string, amount: int, completedCycles: int, totalCycles: int|null, nextChargeAt: string|null}
     */
    public function status(string $mandateId): array
    {
        $data = $this->http->object(new RequestOptions(
            method: 'GET',
            path: $this->mandatePath($mandateId),
            query: ['token' => $this->config->publicToken, ...$this->signMandate($mandateId, 'status')],
        ));

        return [
            'mandateId' => (string) $data['mandate_id'],
            'status' => (string) $data['status'],
            'amount' => (int) $data['amount'],
            'completedCycles' => (int) $data['completed_cycles'],
            'totalCycles' => isset($data['total_cycles']) ? (int) $data['total_cycles'] : null,
            'nextChargeAt' => isset($data['next_charge_at']) ? (string) $data['next_charge_at'] : null,
        ];
    }

    /**
     * Open a checkout for an installment plan's early payment
     * (`POST /api/v2/integration/recurring/{mandate}/pay-early`): `next` pays the
     * next installment now, `remaining` pays everything still due. Send the payer
     * to `checkoutUrl` before `expiresAt`. `amount` is the sum due now in minor
     * units of `currency`; `cycle` is the first cycle it pays.
     *
     * Only the mandate id is signed; `$intent` travels beside the signature. The
     * call carries no idempotency key, so the SDK does not retry it. Refused with
     * 403 when installments are not enabled for the account, and with 422 when the
     * mandate is not an installment plan or the payment is not available now.
     *
     * @return array{checkoutUrl: string, mandateId: string, invoiceId: int, intent: string, amount: int, currency: string, cycle: int, expiresAt: string}
     *
     * @throws PaylinkValidationException When `$intent` is not `next` or `remaining`.
     */
    public function payEarly(string $mandateId, string $intent): array
    {
        if ($intent !== 'next' && $intent !== 'remaining') {
            throw new PaylinkValidationException("`intent` must be 'next' or 'remaining'.", 'intent');
        }

        $data = $this->http->object(new RequestOptions(
            method: 'POST',
            path: $this->mandatePath($mandateId) . '/pay-early',
            body: ['token' => $this->config->publicToken, 'intent' => $intent, ...$this->signMandate($mandateId, 'pay-early')],
        ));

        return [
            'checkoutUrl' => (string) $data['checkout_url'],
            'mandateId' => (string) $data['mandate_id'],
            'invoiceId' => (int) $data['invoice_id'],
            'intent' => (string) $data['intent'],
            'amount' => (int) $data['amount'],
            'currency' => (string) $data['currency'],
            'cycle' => (int) $data['cycle'],
            'expiresAt' => (string) $data['expires_at'],
        ];
    }

    /**
     * Cancel a mandate (`POST /api/v2/integration/recurring/{mandate}/cancel`).
     *
     * @return array<string, mixed>
     */
    public function cancel(string $mandateId): array
    {
        return $this->action($mandateId, 'cancel');
    }

    /**
     * Pause a mandate (`POST /api/v2/integration/recurring/{mandate}/pause`).
     *
     * @return array<string, mixed>
     */
    public function pause(string $mandateId): array
    {
        return $this->action($mandateId, 'pause');
    }

    /**
     * Resume a paused mandate (`POST /api/v2/integration/recurring/{mandate}/resume`).
     *
     * @return array<string, mixed>
     */
    public function resume(string $mandateId): array
    {
        return $this->action($mandateId, 'resume');
    }

    /**
     * @return array<string, mixed>
     */
    private function action(string $mandateId, string $action): array
    {
        return $this->http->object(new RequestOptions(
            method: 'POST',
            path: $this->mandatePath($mandateId) . '/' . $action,
            body: ['token' => $this->config->publicToken, ...$this->signMandate($mandateId, $action)],
        ));
    }

    private function mandatePath(string $mandateId): string
    {
        return '/api/v2/integration/recurring/' . rawurlencode($mandateId);
    }

    /**
     * Both signatures for a mandate call. The only signed value is the mandate id
     * from the URL, which is not trimmed; version 2 binds it to the
     * route's operation name, so a signature for `status` is not valid for
     * `cancel`.
     *
     * @return array{signature: string, signature_v2: string}
     */
    private function signMandate(string $mandateId, string $action): array
    {
        return [
            'signature' => Signature::build([$mandateId], $this->config->hashToken()),
            'signature_v2' => Signature::buildV2(
                SignatureContext::Request,
                ['mandate' => $mandateId],
                $this->config->hashToken(),
                'integration.v2.recurring.' . $action,
            ),
        ];
    }
}
