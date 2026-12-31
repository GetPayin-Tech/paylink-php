<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkSignatureException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Core\SignatureContext;
use GetPayin\Paylink\Core\Webhook\WebhookEventType;
use GetPayin\Paylink\Core\Webhooks;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const WEBHOOK_HASH = 'test_hash_token_abc123';

function webhooksFor(string $hashToken = WEBHOOK_HASH): Webhooks
{
    return makeClient(new FakeTransport, $hashToken)->webhooks;
}

it('verifies every webhook GetPayIn signed, under both signatures', function (): void {
    foreach (goldenV2()['webhooks'] as $golden) {
        $payload = serverWebhook($golden['name']);

        expect(webhooksFor()->isValid($payload))->toBeTrue($golden['name'] . ' (v2)')
            ->and(webhooksFor()->isValid(withoutV2($payload), requireSignatureV2: false))->toBeTrue($golden['name'] . ' (v1)');
    }
});

it('rebuilds the exact text GetPayIn signed, field by field', function (): void {
    $unsigned = ['event_triggered_at', 'timezone', 'auth_code', 'refund_amount', 'refund_currency'];

    foreach (goldenV2()['webhooks'] as $golden) {
        $fields = [];
        foreach ($golden['payload'] as $key => $value) {
            if (! in_array($key, $unsigned, true)) {
                $fields[$key] = $value === null ? '' : (string) $value;
            }
        }

        expect(Signature::canonicalPayload(SignatureContext::Webhook, $fields))->toBe($golden['signed_text_v2'], $golden['name'])
            ->and(Signature::buildV2(SignatureContext::Webhook, $fields, WEBHOOK_HASH))->toBe($golden['signature_v2'], $golden['name']);
    }
});

it('refuses a changed event name, which version 1 never covered', function (): void {
    $payload = serverWebhook('invoice.not_paid');
    $payload['event'] = 'invoice.paid';

    expect(fn () => webhooksFor()->verify($payload))->toThrow(PaylinkSignatureException::class);
});

it('never retries a wrong signature_v2 against version 1', function (): void {
    $payload = serverWebhook('invoice.paid, message null');

    expect(webhooksFor()->isValid($payload))->toBeTrue()
        ->and(webhooksFor()->isValid([...$payload, 'signature_v2' => 'AAAA']))->toBeFalse()
        ->and(webhooksFor()->isValid([...$payload, 'signature_v2' => '']))->toBeFalse();
});

it('refuses a signature_v2 made for a different context', function (): void {
    $payload = serverWebhook('invoice.paid, message null');
    $fields = ['event' => 'invoice.paid', 'success' => '1', 'invoice_id' => '4512', 'invoice_status' => 'PAID', 'message' => ''];
    $payload['signature_v2'] = Signature::buildV2(SignatureContext::Redirect, $fields, WEBHOOK_HASH);

    expect(webhooksFor()->isValid($payload))->toBeFalse();
});

it('treats a null signature_v2 as absent, which the default refuses', function (): void {
    $payload = [...serverWebhook('invoice.paid, message null'), 'signature_v2' => null];

    expect(webhooksFor()->isValid($payload, requireSignatureV2: false))->toBeTrue()
        ->and(webhooksFor()->isValid($payload))->toBeFalse();
});

it('refuses a webhook without signature_v2 by default', function (): void {
    $payload = serverWebhook('invoice.paid, message null');

    expect(webhooksFor()->isValid(withoutV2($payload), requireSignatureV2: false))->toBeTrue()
        ->and(webhooksFor()->isValid(withoutV2($payload)))->toBeFalse()
        ->and(webhooksFor()->isValid(withoutV2($payload), requireSignatureV2: true))->toBeFalse()
        ->and(webhooksFor()->isValid($payload))->toBeTrue()
        ->and(fn () => webhooksFor()->verify(withoutV2($payload)))->toThrow(PaylinkSignatureException::class, 'missing signature_v2');
});

it('signs external_reference on a plain invoice event, in both versions', function (): void {
    $payload = serverWebhook('invoice.paid with an external_reference');

    expect(webhooksFor()->isValid($payload))->toBeTrue()
        ->and(webhooksFor()->isValid(withoutV2($payload), requireSignatureV2: false))->toBeTrue()
        ->and(webhooksFor()->isValid([...$payload, 'external_reference' => '1058']))->toBeFalse()
        ->and(webhooksFor()->isValid(withoutV2([...$payload, 'external_reference' => '1058']), requireSignatureV2: false))->toBeFalse();
});

it('puts external_reference after message in the version 1 text when no block carries it', function (): void {
    $payload = withoutV2(serverWebhook('invoice.paid with an external_reference'));

    expect($payload['signature'])->toBe(Signature::build(['1', '4512', 'PAID', 'Payment successful', '1057'], WEBHOOK_HASH));
});

it('leaves auth_code, event_triggered_at and timezone out of the signature', function (): void {
    $payload = serverWebhook('invoice.paid with an external_reference');

    expect(webhooksFor()->isValid([
        ...$payload,
        'auth_code' => 'OTHER',
        'event_triggered_at' => '2030-01-01T00:00:00+00:00',
        'timezone' => 'EET',
    ]))->toBeTrue();
});

it('refuses a field the signature does not cover', function (): void {
    $payload = serverWebhook('invoice.paid, message null');

    expect(webhooksFor()->isValid([...$payload, 'mandate_id' => 'M-9']))->toBeFalse()
        ->and(webhooksFor()->isValid([...$payload, 'some_future_field' => 'x']))->toBeFalse();
});

it('refuses a value that is not a scalar', function (): void {
    $payload = serverWebhook('invoice.paid, message null');

    expect(webhooksFor()->isValid([...$payload, 'message' => ['nested' => true]]))->toBeFalse();
});

it('exposes the refund extras as unsigned information', function (): void {
    $event = webhooksFor()->verify(serverWebhook('invoice.refunded'));

    expect($event->authCode)->toBe('A1B2C3')
        ->and($event->externalReference)->toBe('1057')
        ->and($event->refundAmount)->toBe('10.50')
        ->and($event->refundCurrency)->toBe('EGP')
        ->and($event->raw['refund_amount'])->toBe('10.50');
});

it('does not sign the refund extras', function (): void {
    $payload = serverWebhook('invoice.refunded');

    expect(webhooksFor()->isValid([...$payload, 'refund_amount' => '99.00', 'refund_currency' => 'USD']))->toBeTrue()
        ->and(webhooksFor()->isValid(withoutV2([...$payload, 'refund_amount' => '99.00']), requireSignatureV2: false))->toBeTrue();
});

it('reads a refund amount that arrives as a number', function (): void {
    $event = webhooksFor()->verify([...serverWebhook('invoice.refunded'), 'refund_amount' => 10.5]);

    expect($event->refundAmount)->toBe('10.5');
});

it('leaves the refund extras null when only version 1 vouched for the payload', function (): void {
    $event = webhooksFor()->verify(withoutV2(serverWebhook('invoice.refunded')), requireSignatureV2: false);

    expect($event->refundAmount)->toBeNull()
        ->and($event->refundCurrency)->toBeNull()
        ->and($event->raw['refund_amount'])->toBe('10.50');
});

it('fills a mandate reference slot where GetPayIn puts it', function (): void {
    $event = webhooksFor()->verify(serverWebhook('subscription.charged, mandate without a reference'));

    expect($event->externalReference)->toBe('order-77');
});

describe('field names under version 2', function (): void {
    it('refuses names outside lowercase letters, digits and underscores', function (string $name): void {
        $payload = serverWebhook('invoice.paid, message null');
        $payload[$name] = 'x';

        expect(webhooksFor()->isValid($payload))->toBeFalse();
    })->with(['a=b', "a\nb", 'Event', 'event-name', 'event name', 'événement', '', "event\n"]);

    it('requires every field the verified event exposes', function (string $field): void {
        $payload = serverWebhook('invoice.paid, message null');
        unset($payload[$field]);

        expect(webhooksFor()->isValid($payload))->toBeFalse();
    })->with(['event', 'success', 'invoice_id', 'invoice_status', 'message']);
});

describe('version 1 when signature_v2 is absent', function (): void {
    it('exposes only the core fields and no verified event name', function (): void {
        $event = webhooksFor()->verify(withoutV2(serverWebhook('subscription.charged, mandate block')), requireSignatureV2: false);

        expect($event->signatureVersion)->toBe(1)
            ->and($event->event)->toBeNull()
            ->and($event->unverifiedEvent)->toBe('subscription.charged')
            ->and($event->success)->toBeTrue()
            ->and($event->invoiceId)->toBe(555)
            ->and($event->invoiceStatus)->toBe('PAID')
            ->and($event->message)->toBeNull()
            ->and($event->unverifiedMessage)->toBe('ok')
            ->and($event->mandateId)->toBeNull()
            ->and($event->externalReference)->toBeNull()
            ->and($event->authCode)->toBeNull()
            ->and($event->raw['mandate_id'])->toBe('M-1');
    });

    it('refuses a payload whose core fields do not have the shape GetPayIn sends', function (string $label, array $change): void {
        $core = ['success' => 1, 'invoice_id' => 4512, 'invoice_status' => 'PAID', 'message' => 'ok', ...$change];
        $signature = Signature::build(
            array_map(static fn (string $key): string => (string) ($core[$key] ?? ''), ['success', 'invoice_id', 'invoice_status', 'message']),
            WEBHOOK_HASH,
        );

        expect(webhooksFor()->isValid(['event' => 'invoice.paid', ...$core, 'signature' => $signature], requireSignatureV2: false))->toBeFalse($label);
    })->with([
        'a success that is not 0 or 1' => ['a success that is not 0 or 1', ['success' => 2]],
        'an empty success' => ['an empty success', ['success' => '']],
        'an invoice_id with a sign' => ['an invoice_id with a sign', ['invoice_id' => '-4512']],
        'an invoice_id that is not whole' => ['an invoice_id that is not whole', ['invoice_id' => 45.12]],
        'an invoice_id with letters' => ['an invoice_id with letters', ['invoice_id' => '45x12']],
        'an invoice_id with a trailing newline' => ['an invoice_id with a trailing newline', ['invoice_id' => "4512\n"]],
        'an unknown invoice_status' => ['an unknown invoice_status', ['invoice_status' => 'PAID2']],
        'a message that is not text' => ['a message that is not text', ['message' => 7]],
    ]);

    it('accepts the authorization statuses a held payment reports', function (string $status): void {
        $payload = [
            'event' => 'invoice.authorized', 'success' => 1, 'invoice_id' => 9, 'invoice_status' => $status,
            'message' => null, 'signature' => Signature::build(['1', '9', $status, ''], WEBHOOK_HASH),
        ];

        expect(webhooksFor()->isValid($payload, requireSignatureV2: false))->toBeTrue();
    })->with(['AUTHORIZED', 'CAPTURED', 'VOIDED', 'PARTIALLY_REFUNDED']);

    it('leaves the message unverified', function (): void {
        $payload = withoutV2(serverWebhook('invoice.paid with an external_reference'));
        $event = webhooksFor()->verify($payload, requireSignatureV2: false);

        expect($event->message)->toBeNull()
            ->and($event->unverifiedMessage)->toBe('Payment successful');
    });
});

it('lists exactly the events GetPayIn can send', function (): void {
    $cases = array_map(static fn (WebhookEventType $case): string => $case->value, WebhookEventType::cases());

    expect($cases)->toEqualCanonicalizing(goldenV2()['webhookEvents']);
});

it('refuses an empty hashToken override instead of signing with an empty key', function (): void {
    $payload = serverWebhook('invoice.paid with an external_reference');

    expect(fn () => webhooksFor()->verify($payload, ''))->toThrow(PaylinkValidationException::class)
        ->and(fn () => webhooksFor()->isValid($payload, ''))->toThrow(PaylinkValidationException::class)
        ->and(webhooksFor()->isValid($payload, WEBHOOK_HASH))->toBeTrue();
});

describe('a value that cannot be signed', function (): void {
    it('is refused by verify with PaylinkSignatureException and by isValid as false', function (mixed $value): void {
        $payload = [...serverWebhook('invoice.paid, message null'), 'invoice_status' => $value];

        expect(fn () => webhooksFor()->verify($payload))->toThrow(PaylinkSignatureException::class)
            ->and(webhooksFor()->isValid($payload))->toBeFalse();
    })->with([
        'a number too large to hold' => [json_decode('1e400', true)],
        'a negative number too large to hold' => [json_decode('-1e400', true)],
        'not a number' => [NAN],
    ]);

    it('is refused under version 1 too', function (): void {
        $payload = withoutV2([...serverWebhook('card_token.created'), 'card_brand' => json_decode('1e400', true)]);

        expect(fn () => webhooksFor()->verify($payload, requireSignatureV2: false))->toThrow(PaylinkSignatureException::class)
            ->and(webhooksFor()->isValid($payload, requireSignatureV2: false))->toBeFalse();
    });
});
