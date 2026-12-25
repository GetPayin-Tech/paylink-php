<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Webhook;

/**
 * A verified webhook event with camelCase fields; `raw` holds the full decoded
 * payload. Compare `event` against {@see WebhookEventType} to branch by type.
 *
 * `signatureVersion` says which signature vouched for it. At version 2 every
 * field the signature covers is authenticated, `event` included. At version 1
 * only `success`, `invoiceId` and `invoiceStatus` are: `event` is null because
 * version 1 does not cover the event name (the name the payload claims is in
 * `unverifiedEvent`), `message` is null because the SDK trusts more fields
 * under version 2, which binds each value to its field (the text the payload
 * claims is in `unverifiedMessage`), and the fields after it stay on `raw` only.
 *
 * `eventTriggeredAt`, `timezone`, `authCode`, `refundAmount` and `refundCurrency`
 * are delivered outside both signatures. Read them as information, not proof; for
 * a refund, confirm the amount against your own refund record or the GetPayIn
 * dashboard if it matters: `payments->checkStatus` does not return an amount.
 *
 * The card properties are filled only on `card_token.created`, and only once the
 * card was actually vaulted: a `card_token.failed` event carries the tokenisation
 * and nothing else. They sit after `raw` so that positional construction of an
 * event built before they existed still works.
 */
final class WebhookEvent
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly ?string $event,
        public readonly ?string $eventTriggeredAt,
        public readonly ?string $timezone,
        public readonly bool $success,
        public readonly ?int $invoiceId,
        public readonly ?string $invoiceStatus,
        public readonly ?string $message,
        public readonly ?string $authCode,
        public readonly ?string $mandateId,
        public readonly ?string $externalReference,
        public readonly ?string $subscriptionStatus,
        public readonly array $raw,
        public readonly ?string $tokenizationId = null,
        public readonly ?string $cardToken = null,
        public readonly ?string $cardBrand = null,
        public readonly ?string $cardLast4 = null,
        public readonly ?string $cardExpMonth = null,
        public readonly ?string $cardExpYear = null,
        public readonly int $signatureVersion = 2,
        public readonly ?string $unverifiedEvent = null,
        public readonly ?string $unverifiedMessage = null,
        public readonly ?string $refundAmount = null,
        public readonly ?string $refundCurrency = null,
    ) {}

    /**
     * Resolve the verified event string to a {@see WebhookEventType}, or null if
     * it is unknown, or if only a version 1 signature vouched for the payload
     * (the name is not authenticated then).
     */
    public function type(): ?WebhookEventType
    {
        return $this->event === null ? null : WebhookEventType::tryFrom($this->event);
    }
}
