<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core;

use GetPayin\Paylink\Core\Concerns\LogsAction;
use GetPayin\Paylink\Core\Exceptions\PaylinkException;
use GetPayin\Paylink\Core\Exceptions\PaylinkSignatureException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Internal\CoreFields;
use GetPayin\Paylink\Core\Webhook\WebhookEvent;
use JsonException;
use Psr\Log\LoggerInterface;

/**
 * Verifies the webhooks GetPayIn delivers to your server and maps the payload to
 * a {@see WebhookEvent}.
 *
 * Every delivery carries two signatures. `signature_v2` signs each field by name
 * together with the event name, under the `webhook` context, and a payload whose
 * `signature_v2` does not verify is refused. `signature` (version 1) does not
 * cover the event name. It is checked only when you pass
 * `requireSignatureV2: false` and the payload has no `signature_v2`, and then
 * only against the exact shape GetPayIn sends.
 */
final class Webhooks
{
    use LogsAction;

    /** Always-signed webhook fields, in concatenation order (null renders as ''). */
    private const ALWAYS_SIGNED = ['success', 'invoice_id', 'invoice_status', 'message'];

    /**
     * Fields a webhook carries that neither signature covers. A version 2
     * check leaves them out, and a receiver must not treat any of them as
     * authenticated.
     */
    private const UNSIGNED = [
        'signature',
        'signature_v2',
        'event_triggered_at',
        'timezone',
        'auth_code',
        'refund_amount',
        'refund_currency',
    ];

    /**
     * The names a webhook field can have: lowercase letters, digits and
     * underscores. A name with any other character is
     * refused. `\z` rather than `$`, which would also accept a trailing newline.
     */
    private const FIELD_NAME = '/^[a-z0-9_]+\z/';

    /** Fields every version 2 delivery carries, because the verified event exposes them. */
    private const REQUIRED_V2 = ['event', 'success', 'invoice_id', 'invoice_status', 'message'];

    /**
     * The fields a recurring mandate adds, in signing order.
     *
     * `auth_code` is not signed, so it is deliberately absent here. Getting
     * membership backwards breaks verification for every webhook carrying the
     * field.
     */
    private const MANDATE_SIGNED = ['mandate_id', 'external_reference', 'subscription_status'];

    /**
     * The fields a card-token event adds, in signing order.
     *
     * `card_token.created` and `card_token.failed` are the only events that carry
     * a tokenization. `tokenization_id` and `external_reference` come first, then
     * the card's details, which are present only when the card was saved, so a
     * failed tokenization signs the first two alone.
     *
     * Order matters because the version 1 signature is a separator-less
     * concatenation: on an event with no mandate, `external_reference` is signed
     * AFTER `tokenization_id`, not at the position it holds on a subscription
     * event.
     */
    private const TOKENIZATION_SIGNED = [
        'tokenization_id',
        'external_reference',
        'card_token',
        'card_brand',
        'card_last4',
        'card_exp_month',
        'card_exp_year',
    ];

    public function __construct(private readonly Config $config) {}

    /**
     * Verify an inbound webhook and return the parsed event. Accepts the decoded
     * array or the raw JSON string. Pass `$hashToken` to verify a webhook for a
     * different integration than the client's. Throws
     * {@see PaylinkSignatureException} if the signature is missing or wrong, and
     * {@see PaylinkValidationException} when `$hashToken` is given but empty.
     *
     * `signature_v2` is required by default: a payload without it throws
     * {@see PaylinkSignatureException}. When the payload carries `signature_v2` it
     * must verify, and a mismatch is never retried against version 1. Pass
     * `requireSignatureV2: false` to accept a payload with no `signature_v2`; it
     * is then checked against `signature`, and the result has `signatureVersion`
     * 1, leaves `event` null (version 1 does not authenticate the name, see
     * `unverifiedEvent`) and vouches only for `success`, `invoiceId` and
     * `invoiceStatus`; `message` is on `unverifiedMessage`.
     *
     * A payload value that cannot be turned into text for signing (for example
     * a number too large to hold) throws {@see PaylinkSignatureException}.
     *
     * GetPayIn webhook signatures carry no timestamp, so verifying one does not
     * tell you whether you have seen the delivery before: pair it with your own
     * idempotency on `invoice_id`.
     *
     * @param  array<string, mixed>|string  $payload
     */
    public function verify(array | string $payload, #[\SensitiveParameter] ?string $hashToken = null, bool $requireSignatureV2 = true): WebhookEvent
    {
        if ($hashToken === '') {
            throw new PaylinkValidationException('`hashToken` must be a non-empty string.', 'hashToken');
        }

        $parsed = $this->parse($payload);
        $hashToken ??= $this->config->hashToken();
        $providedV2 = $parsed['signature_v2'] ?? null;

        if ($providedV2 !== null) {
            return $this->verifyV2($parsed, $providedV2, $hashToken);
        }

        if ($requireSignatureV2) {
            $this->logWarning('Webhook rejected: missing signature_v2', ['event' => $this->loggable($parsed['event'] ?? null)]);

            throw new PaylinkSignatureException('Webhook payload is missing signature_v2.');
        }

        return $this->verifyV1($parsed, $hashToken);
    }

    protected function logger(): LoggerInterface
    {
        return $this->config->logger;
    }

    /**
     * Variant of {@see verify()} that returns false instead of throwing
     * {@see PaylinkSignatureException}. It still throws
     * {@see PaylinkValidationException} when `$hashToken` is given but empty, and
     * {@see PaylinkException} when a string payload is not a JSON object. A
     * payload without `signature_v2` is invalid unless you pass
     * `requireSignatureV2: false`.
     *
     * @param  array<string, mixed>|string  $payload
     */
    public function isValid(array | string $payload, #[\SensitiveParameter] ?string $hashToken = null, bool $requireSignatureV2 = true): bool
    {
        try {
            $this->verify($payload, $hashToken, $requireSignatureV2);

            return true;
        } catch (PaylinkSignatureException) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function verifyV2(array $parsed, mixed $provided, #[\SensitiveParameter] string $hashToken): WebhookEvent
    {
        if (! is_string($provided) || $provided === '') {
            $this->logWarning('Webhook rejected: empty signature_v2', ['event' => $this->loggable($parsed['event'] ?? null)]);

            throw new PaylinkSignatureException('Webhook payload has an empty signature_v2.');
        }

        try {
            $expected = $this->computeSignatureV2($parsed, $hashToken);
        } catch (PaylinkSignatureException $error) {
            $this->logWarning('Webhook rejected: ' . $error->getMessage(), ['event' => $this->loggable($parsed['event'] ?? null)]);

            throw $error;
        }

        if (! Signature::equals($expected, $provided)) {
            $this->logWarning('Webhook rejected: signature mismatch', [
                'event' => $this->loggable($parsed['event'] ?? null),
                'invoice_id' => $this->loggable($parsed['invoice_id'] ?? null),
            ]);

            throw new PaylinkSignatureException;
        }

        return $this->toEvent($parsed);
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function verifyV1(array $parsed, #[\SensitiveParameter] string $hashToken): WebhookEvent
    {
        $provided = $parsed['signature'] ?? null;

        if (! is_string($provided) || $provided === '') {
            $this->logWarning('Webhook rejected: missing signature', ['event' => $this->loggable($parsed['event'] ?? null)]);

            throw new PaylinkSignatureException('Webhook payload is missing a signature.');
        }

        $this->assertVersionOneShape($parsed);

        if (! Signature::equals($this->computeSignature($parsed, $hashToken), $provided)) {
            $this->logWarning('Webhook rejected: signature mismatch', [
                'event' => $this->loggable($parsed['event'] ?? null),
                'invoice_id' => $this->loggable($parsed['invoice_id'] ?? null),
            ]);

            throw new PaylinkSignatureException;
        }

        return $this->toLegacyEvent($parsed);
    }

    /**
     * One payload field as text: a scalar is cast to a string, anything else
     * (absent, null, a list) is null.
     *
     * @param  array<string, mixed>  $payload
     */
    private function text(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /** A value that is safe to put in a log context: a scalar or null, never a structure. */
    private function loggable(mixed $value): string | int | float | bool | null
    {
        return is_scalar($value) ? $value : null;
    }

    /**
     * The version 1 signature of a payload, rebuilt from the documented fields.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws PaylinkSignatureException
     */
    private function computeSignature(array $payload, #[\SensitiveParameter] string $hashToken): string
    {
        try {
            $values = array_map(
                static fn (string $key): string => Coerce::toString($payload[$key] ?? null),
                $this->signedKeys($payload),
            );
        } catch (PaylinkException) {
            $this->logWarning('Webhook rejected: unreadable field', ['event' => $this->loggable($payload['event'] ?? null)]);

            throw new PaylinkSignatureException('Webhook payload has a field that cannot be read as text.');
        }

        return Signature::build($values, $hashToken);
    }

    /**
     * The version 2 signature of a payload, as documented:
     * every field the payload carries except the unsigned ones, with the event
     * name among them, under the `webhook` context.
     *
     * GetPayIn signs every field of a webhook except the unsigned ones. A payload
     * with a field that was not signed does not verify. A value that is not a
     * scalar cannot have been signed and fails the same way.
     *
     * Every name must be a plain field name, and the fields the verified event
     * exposes must all be present, otherwise the webhook is refused.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws PaylinkSignatureException
     */
    private function computeSignatureV2(array $payload, #[\SensitiveParameter] string $hashToken): string
    {
        $fields = [];

        foreach ($payload as $key => $value) {
            $name = (string) $key;

            if (preg_match(self::FIELD_NAME, $name) !== 1) {
                throw new PaylinkSignatureException('Webhook payload has a field with an invalid name.');
            }

            if (in_array($name, self::UNSIGNED, true)) {
                continue;
            }

            if (is_array($value) || is_object($value)) {
                throw new PaylinkSignatureException("Webhook field \"{$name}\" is not a scalar value.");
            }

            try {
                $fields[$name] = Coerce::toString($value);
            } catch (PaylinkException) {
                throw new PaylinkSignatureException("Webhook field \"{$name}\" cannot be read as text.");
            }
        }

        foreach (self::REQUIRED_V2 as $required) {
            if (! array_key_exists($required, $payload)) {
                throw new PaylinkSignatureException("Webhook payload is missing \"{$required}\".");
            }
        }

        return Signature::buildV2(SignatureContext::Webhook, $fields, $hashToken);
    }

    /**
     * Refuse a payload that does not have the shape GetPayIn sends before a
     * version 1 signature is even compared.
     *
     * Version 2 binds each value to its field and to the event, so the SDK trusts
     * more fields under it. Under version 1 the core fields are pinned to their
     * real shapes: `success` is one digit, `invoice_id` is digits, and
     * `invoice_status` is one of a closed list.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws PaylinkSignatureException
     */
    private function assertVersionOneShape(array $payload): void
    {
        $valid = CoreFields::hasValidShape(
            $payload['success'] ?? null,
            $payload['invoice_id'] ?? null,
            $payload['invoice_status'] ?? null,
            $payload['message'] ?? null,
        );

        if (! $valid) {
            $this->logWarning('Webhook rejected: unexpected shape', ['event' => $this->loggable($payload['event'] ?? null)]);

            throw new PaylinkSignatureException('Webhook payload does not have the expected shape.');
        }
    }

    /**
     * The field names the version 1 signature covers, in wire order.
     *
     * The payload carries a block of mandate fields when the invoice belongs to a
     * mandate and a block of tokenization fields when the event is about a card.
     * A block counts only when its leading field is present, and a field that
     * appears in two blocks is signed once, at its first position:
     * `external_reference` belongs to whichever block comes first.
     *
     * When no block carried it, `external_reference` follows `message` on a plain
     * invoice event.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    private function signedKeys(array $payload): array
    {
        $keys = self::ALWAYS_SIGNED;

        foreach ([self::MANDATE_SIGNED, self::TOKENIZATION_SIGNED] as $block) {
            if (! array_key_exists($block[0], $payload)) {
                continue;
            }

            foreach ($block as $key) {
                if (array_key_exists($key, $payload) && ! in_array($key, $keys, true)) {
                    $keys[] = $key;
                }
            }
        }

        if (array_key_exists('external_reference', $payload) && ! in_array('external_reference', $keys, true)) {
            $keys[] = 'external_reference';
        }

        return $keys;
    }

    /**
     * Normalize the payload to a decoded array.
     *
     * @param  array<string, mixed>|string  $payload
     * @return array<string, mixed>
     *
     * @throws PaylinkException When a string payload is not a JSON object.
     */
    private function parse(array | string $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new PaylinkException('Webhook payload is not valid JSON.', 0, $error);
        }

        if (! is_array($decoded)) {
            throw new PaylinkException('Webhook payload is not a JSON object.');
        }

        return $decoded;
    }

    /**
     * The event for a payload whose version 2 signature verified. Every field of
     * the payload that the signature covers is authenticated, the event name
     * included. `eventTriggeredAt`, `timezone`, `authCode`, `refundAmount` and
     * `refundCurrency` are delivered outside the signature and are not.
     *
     * @param  array<string, mixed>  $payload
     */
    private function toEvent(array $payload): WebhookEvent
    {
        return new WebhookEvent(
            event: $this->text($payload, 'event') ?? '',
            eventTriggeredAt: $this->text($payload, 'event_triggered_at'),
            timezone: $this->text($payload, 'timezone'),
            success: (int) ($payload['success'] ?? 0) === 1,
            invoiceId: is_scalar($payload['invoice_id'] ?? null) ? (int) $payload['invoice_id'] : null,
            invoiceStatus: $this->text($payload, 'invoice_status'),
            message: $this->text($payload, 'message'),
            authCode: $this->text($payload, 'auth_code'),
            mandateId: $this->text($payload, 'mandate_id'),
            externalReference: $this->text($payload, 'external_reference'),
            subscriptionStatus: $this->text($payload, 'subscription_status'),
            raw: $payload,
            tokenizationId: $this->text($payload, 'tokenization_id'),
            cardToken: $this->text($payload, 'card_token'),
            cardBrand: $this->text($payload, 'card_brand'),
            cardLast4: $this->text($payload, 'card_last4'),
            cardExpMonth: $this->text($payload, 'card_exp_month'),
            cardExpYear: $this->text($payload, 'card_exp_year'),
            signatureVersion: 2,
            refundAmount: $this->text($payload, 'refund_amount'),
            refundCurrency: $this->text($payload, 'refund_currency'),
        );
    }

    /**
     * The event for a payload that only a version 1 signature vouched for. Only
     * `success`, `invoiceId` and `invoiceStatus` are trusted, because their
     * shapes are fixed. Version 2 binds each value to its field and to the
     * event, so the SDK trusts more fields under it: `message`, the fields after
     * it (a reference, a mandate or card detail) and the event name are not
     * trusted here. The claimed event name is on `unverifiedEvent` and the
     * claimed message on `unverifiedMessage`; the rest stay on `raw`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function toLegacyEvent(array $payload): WebhookEvent
    {
        return new WebhookEvent(
            event: null,
            eventTriggeredAt: null,
            timezone: null,
            success: (int) $payload['success'] === 1,
            invoiceId: (int) $payload['invoice_id'],
            invoiceStatus: (string) $payload['invoice_status'],
            message: null,
            authCode: null,
            mandateId: null,
            externalReference: null,
            subscriptionStatus: null,
            raw: $payload,
            signatureVersion: 1,
            unverifiedEvent: $this->text($payload, 'event'),
            unverifiedMessage: $this->text($payload, 'message'),
        );
    }
}
