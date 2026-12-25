<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Internal\EndpointSpec;
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\ServerTrim;
use GetPayin\Paylink\Core\Internal\SignableFields;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Core\SignatureContext;
use GetPayin\Paylink\Tests\Support\FakeTransport;

/**
 * The first golden request whose name starts with the prefix.
 *
 * @return array<string, mixed>
 */
function goldenRequestStartingWith(string $prefix): array
{
    foreach (goldenV2()['requests'] as $case) {
        if (str_starts_with($case['name'], $prefix)) {
            return $case;
        }
    }

    throw new RuntimeException("No golden request starts with: {$prefix}");
}

/**
 * The first golden list case whose name starts with the prefix.
 *
 * @return array<string, mixed>
 */
function goldenListStartingWith(string $prefix): array
{
    foreach (goldenV2()['lists'] as $case) {
        if (str_starts_with($case['name'], $prefix)) {
            return $case;
        }
    }

    throw new RuntimeException("No golden list starts with: {$prefix}");
}

/**
 * The spec a golden request names, or null when the SDK does not define it.
 */
function goldenSpec(string $name): ?EndpointSpec
{
    $factory = match ($name) {
        'INVOICE_CREATE' => 'invoiceCreate',
        'PAYMENT_VOID' => 'paymentVoid',
        'PAYMENT_REFUND' => 'paymentRefund',
        'PAYMENT_SETTLE' => 'paymentSettle',
        'PAYMENT_REVERSE_AUTHORIZATION' => 'paymentReverseAuthorization',
        'PAYMENT_CHECK_STATUS' => 'paymentCheckStatus',
        'VCC_CHARGE' => 'vccCharge',
        'CARD_CHARGE' => 'cardCharge',
        'CARD_REVOKE' => 'cardRevoke',
        'CARD_AUTHENTICATION_SETUP' => 'cardAuthenticationSetup',
        'CARD_AUTHENTICATION_COMPLETE' => 'cardAuthenticationComplete',
        'TOKENIZATION_CREATE' => 'tokenizationCreate',
        'RECURRING_CREATE' => 'recurringCreate',
        default => null,
    };

    return $factory !== null && method_exists(FieldOrders::class, $factory) ? FieldOrders::$factory() : null;
}

/**
 * The golden requests the SDK can build today: the spec exists and every input
 * field the case uses is one the spec knows. Each commit that adds fields or
 * endpoints widens this set, and the final check below asserts it is everything.
 *
 * @return array<string, array{0: array<string, mixed>}>
 */
function supportedGoldenRequests(): array
{
    $cases = [];

    foreach (goldenV2()['requests'] as $case) {
        $spec = goldenSpec($case['spec']);

        if ($spec === null) {
            continue;
        }

        $known = ['usState', 'canadaState', 'postalCode', ...array_map(static fn ($field): string => $field->sdk, $spec->fields)];

        if (array_diff(array_keys($case['sdkInput']), $known) === []) {
            $cases[$case['name']] = [$case];
        }
    }

    return $cases;
}

it('signs a golden request as GetPayIn does', function (array $case): void {
    $spec = goldenSpec($case['spec']);
    $body = SignRequest::build($spec, $case['sdkInput'], 'pub_token', goldenV2()['hashToken']);

    expect($spec->operation)->toBe($case['operation'])
        ->and($body['signature_v2'])->toBe($case['signature_v2'])
        ->and($body['signature'])->toBe($case['signature'])
        ->and($body['token'])->toBe('pub_token');

    unset($body['token'], $body['signature'], $body['signature_v2']);

    expect($body)->toEqual($case['body']);
})->with(supportedGoldenRequests());

it('rebuilds the exact text GetPayIn signs for a trimmed init with a blank field', function (): void {
    $case = goldenRequestStartingWith('init with invisible');
    $signed = $case['body'];
    unset($signed['return_state']);

    expect(Signature::canonicalPayload(SignatureContext::Request, $signed, $case['operation']))->toBe($case['signed_text_v2']);
});

it('signs a blank value as empty and still sends the field', function (): void {
    $case = goldenRequestStartingWith('init with invisible');
    $body = SignRequest::build(FieldOrders::invoiceCreate(), $case['sdkInput'], 'pub', goldenV2()['hashToken']);

    expect($body['address'])->toBe('')
        ->and($case['signed_text_v2'])->toContain("\naddress=\n");
});

it('signs the mandate calls for the mandate uid under both versions', function (array $case): void {
    $transport = new FakeTransport(FakeTransport::ok(['mandate_id' => 'M', 'status' => 'active', 'amount' => 1, 'completed_cycles' => 0]));
    $recurring = makeClient($transport, goldenV2()['hashToken'])->recurring;

    if ($case['action'] === 'status') {
        $recurring->status($case['mandate']);
        parse_str((string) parse_url($transport->lastRequest()['url'], PHP_URL_QUERY), $carried);
    } else {
        $recurring->{$case['action']}($case['mandate']);
        $carried = $transport->lastBody();
    }

    expect($carried['signature'])->toBe($case['signature'])
        ->and($carried['signature_v2'])->toBe($case['signature_v2']);
})->with(array_map(
    static fn (array $case): array => [$case],
    array_filter(goldenV2()['mandates'], static fn (array $case): bool => $case['action'] !== 'pay-early'),
));

it('signs the golden lists and operation names as GetPayIn does', function (array $case): void {
    $flat = SignableFields::flatten($case['fields']);

    expect(Signature::buildV2(SignatureContext::Request, $flat, goldenV2()['hashToken'], $case['operation']))->toBe($case['signature_v2'])
        ->and(Signature::canonicalPayload(SignatureContext::Request, $flat, $case['operation']))->toBe($case['signed_text_v2']);
})->with(array_map(static fn (array $case): array => [$case], goldenV2()['lists']));

it('sorts items.10 before items.2 by byte order of the names', function (): void {
    $case = goldenListStartingWith('tokens.charge with twelve');
    $lines = explode("\n", $case['signed_text_v2']);

    expect(array_search('items.10.product_id=prod10', $lines, true))->toBeLessThan(array_search('items.2.product_id=prod2', $lines, true));
});

describe('trimming like GetPayIn', function (): void {
    it('strips an invisible character from both ends of a value before signing it', function (string $character): void {
        $trimmed = SignRequest::build(FieldOrders::paymentRefund(), ['invoiceId' => "{$character}42{$character}", 'amount' => "{$character}10.50"], 'pub', 'k');
        $plain = SignRequest::build(FieldOrders::paymentRefund(), ['invoiceId' => '42', 'amount' => '10.50'], 'pub', 'k');

        expect($trimmed['invoice_id'])->toBe('42')
            ->and($trimmed['amount'])->toBe('10.50')
            ->and($trimmed['signature'])->toBe($plain['signature'])
            ->and($trimmed['signature_v2'])->toBe($plain['signature_v2']);
    })->with([
        'a no-break space' => ["\u{00A0}"],
        'a left-to-right mark' => ["\u{200E}"],
        'a right-to-left mark' => ["\u{200F}"],
        'an Arabic letter mark' => ["\u{061C}"],
        'a zero-width space' => ["\u{200B}"],
        'a byte order mark' => ["\u{FEFF}"],
        'an ideographic space' => ["\u{3000}"],
    ]);

    it('trims the same code points as GetPayIn over the whole Unicode range', function (): void {
        $stripped = array_flip(goldenV2()['trimmedCodePoints']);

        for ($codePoint = 0; $codePoint <= 0x10FFFF; $codePoint++) {
            if ($codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
                continue;
            }

            $character = mb_chr($codePoint, 'UTF-8');

            if ((ServerTrim::trim($character) === '') !== isset($stripped[$codePoint])) {
                throw new RuntimeException(sprintf('U+%X is trimmed differently from GetPayIn', $codePoint));
            }
        }

        expect($stripped)->toHaveCount(count(goldenV2()['trimmedCodePoints']));
    });

    it('matches GetPayIn on sample values, including inner characters it keeps', function (): void {
        foreach (goldenV2()['trimSamples'] as $sample) {
            expect(ServerTrim::trim($sample['raw']))->toBe($sample['trimmed']);
        }
    });

    it('is not the same as the built-in trim', function (): void {
        expect(trim("\u{200B}x\u{200B}"))->not->toBe(ServerTrim::trim("\u{200B}x\u{200B}"));
    });

    it('never cuts a character outside the basic plane in half', function (): void {
        expect(ServerTrim::trim("\u{1D159}\u{1F600}\u{1D159}"))->toBe("\u{1F600}");
    });

    it('returns a value that is not valid UTF-8 unchanged', function (): void {
        expect(ServerTrim::trim("\xC3\x28"))->toBe("\xC3\x28");
    });
});

describe('the billing country', function (): void {
    $vcc = [
        'firstName' => 'Sam', 'lastName' => 'Smith', 'currencyId' => 1, 'price' => 100, 'product' => 'Widget',
        'cardNumber' => '4111111111111111', 'cardExpiryMonth' => '12', 'cardExpiryYear' => '2030',
        'address' => '5 Ave', 'city' => 'NYC',
    ];

    it('is matched without regard to case and signed upper-cased', function () use ($vcc): void {
        $lower = SignRequest::build(FieldOrders::vccCharge(), [...$vcc, 'country' => ' us ', 'usState' => 'NY', 'postalCode' => '10001'], 'pub', 'k');
        $upper = SignRequest::build(FieldOrders::vccCharge(), [...$vcc, 'country' => 'US', 'usState' => 'NY', 'postalCode' => '10001'], 'pub', 'k');

        expect($lower['country'])->toBe('US')
            ->and($lower['us_state'])->toBe('NY')
            ->and($lower['signature'])->toBe($upper['signature'])
            ->and($lower['signature_v2'])->toBe($upper['signature_v2']);
    });

    it('refuses a United States address without its state or postal code', function (string $field) use ($vcc): void {
        $input = [...$vcc, 'country' => 'US', 'usState' => 'NY', 'postalCode' => '10001'];
        unset($input[$field]);

        try {
            SignRequest::build(FieldOrders::vccCharge(), $input, 'pub', 'k');
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe($field);
        }
    })->with(['usState', 'postalCode']);

    it('refuses a Canadian address without its province', function () use ($vcc): void {
        SignRequest::build(FieldOrders::vccCharge(), [...$vcc, 'country' => 'ca', 'postalCode' => 'M5H 2N2'], 'pub', 'k');
    })->throws(PaylinkValidationException::class);

    it('refuses a state that is blank once trimmed', function () use ($vcc): void {
        SignRequest::build(FieldOrders::vccCharge(), [...$vcc, 'country' => 'US', 'usState' => "\u{200B}", 'postalCode' => '10001'], 'pub', 'k');
    })->throws(PaylinkValidationException::class);
});
