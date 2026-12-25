<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Core\SignatureContext;

it('escapes a backslash, a newline and a carriage return', function (): void {
    expect(Signature::escapeValue("a\\b\nc\rd"))->toBe('a\\\\b\\nc\\rd');
});

it('puts the context first and sorts the fields by byte order', function (): void {
    $text = Signature::canonicalPayload(SignatureContext::Request, ['b' => '2', 'a' => '1', 'items.10.quantity' => '3', 'items.2.quantity' => '4'], 'integration.v2.init');

    expect($text)->toBe("request:integration.v2.init\na=1\nb=2\nitems.10.quantity=3\nitems.2.quantity=4");
});

it('names no operation for a webhook or a return link', function (): void {
    expect(Signature::canonicalPayload(SignatureContext::Webhook, ['a' => '1']))->toBe("webhook\na=1")
        ->and(Signature::canonicalPayload(SignatureContext::Redirect, ['a' => '1'], '  '))->toBe("redirect\na=1");
});

it('does not depend on the order the fields were built in', function (): void {
    $first = Signature::buildV2(SignatureContext::Request, ['a' => '1', 'b' => '2'], 'k', 'integration.void');
    $second = Signature::buildV2(SignatureContext::Request, ['b' => '2', 'a' => '1'], 'k', 'integration.void');

    expect($first)->toBe($second);
});

it('binds the signature to the context and the operation', function (): void {
    $fields = ['invoice_id' => '1'];

    expect(Signature::buildV2(SignatureContext::Request, $fields, 'k', 'integration.void'))
        ->not->toBe(Signature::buildV2(SignatureContext::Request, $fields, 'k', 'integration.check-status'))
        ->not->toBe(Signature::buildV2(SignatureContext::Webhook, $fields, 'k', 'integration.void'));
});
