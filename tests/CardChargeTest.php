<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeAlreadySubmittedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeUnconfirmedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkIdempotencyKeyException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const CHARGE_PAID = ['success' => true, 'data' => [
    'invoice_id' => 11, 'invoice_number' => 'INV-11', 'amount' => 100, 'currency' => 'USD', 'paid_status' => 'PAID', 'card_token' => 'tok_1',
]];

const CHARGE_CHALLENGE = [
    'success' => false, 'status' => 'requires_authentication', 'message' => 'The issuer needs the payer to authenticate.',
    'data' => ['invoice_id' => 12, 'card_token' => 'tok_1', 'step_up_url' => 'https://issuer.example/stepup', 'access_token' => 'jwt.value', 'authentication_transaction_id' => 'txn_8841'],
];

const CHARGE_BASE = ['cardToken' => 'tok_1', 'initiator' => 'customer', 'currency' => 'USD', 'price' => '100.00', 'product' => 'Widget'];
const CHARGE_AUTH = ['authenticationReturnUrl' => 'https://shop.example.com/3ds/return', 'authenticationReferenceId' => 'ref_1'];

/**
 * @return array{0: PaylinkClient, 1: FakeTransport}
 */
function chargeClient(Response ...$responses): array
{
    $transport = new FakeTransport(...$responses);

    return [makeClient($transport, goldenV2()['hashToken']), $transport];
}

/**
 * Every charge answer the SDK refuses as an unknown outcome, by name: the body
 * and the status it arrives with.
 *
 * @return array<string, array{0: string, 1: int}>
 */
function refusedChargeBodies(): array
{
    $bodies = [
        'an empty array' => ['{"success":true,"data":[]}', 202],
        'a list' => ['{"success":true,"data":[1,2]}', 200],
        'no success' => [json_encode(['data' => CHARGE_PAID['data']]), 200],
        'success "yes"' => [json_encode(['success' => 'yes', 'data' => CHARGE_PAID['data']]), 201],
        'a step-up request with no data' => ['{"status":"requires_authentication","success":false}', 202],
        'a step-up request on a 200' => [json_encode(CHARGE_CHALLENGE), 200],
        'a step-up request on a 201' => [json_encode(CHARGE_CHALLENGE), 201],
        'a step-up request with success true' => [json_encode(['success' => true] + CHARGE_CHALLENGE), 202],
        'a step-up request with no success' => [json_encode(array_diff_key(CHARGE_CHALLENGE, ['success' => 1])), 202],
    ];

    foreach (array_keys(CHARGE_PAID['data']) as $field) {
        foreach (['null' => null, 'a list' => [1], 'an object' => ['a' => 1]] as $kind => $value) {
            $bodies["a charge with {$field} {$kind}"] = [json_encode(['success' => true, 'data' => [$field => $value] + CHARGE_PAID['data']]), 200];
        }

        $bodies["a charge without {$field}"] = [json_encode(['success' => true, 'data' => array_diff_key(CHARGE_PAID['data'], [$field => 1])]), 201];
    }

    foreach (array_keys(CHARGE_CHALLENGE['data']) as $field) {
        foreach (['null' => null, 'a list' => [1], 'an object' => ['a' => 1]] as $kind => $value) {
            $bodies["a step-up request with {$field} {$kind}"] = [json_encode([...CHARGE_CHALLENGE, 'data' => [$field => $value] + CHARGE_CHALLENGE['data']]), 202];
        }

        $bodies["a step-up request without {$field}"] = [json_encode([...CHARGE_CHALLENGE, 'data' => array_diff_key(CHARGE_CHALLENGE['data'], [$field => 1])]), 202];
    }

    return $bodies;
}

describe('without the new fields', function (): void {
    it('sends the body and signature it always sent and returns a paid result', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_PAID, 201));

        $result = $client->cards->charge([...CHARGE_BASE, 'firstName' => 'A', 'lastName' => 'B', 'country' => 'EG', 'address' => 'a', 'city' => 'c']);
        $body = $transport->lastBody();

        expect(array_keys($body))->toEqualCanonicalizing(['card_token', 'initiator', 'first_name', 'last_name', 'currency', 'price', 'product', 'country', 'address', 'city', 'token', 'signature', 'signature_v2'])
            ->and($body['signature'])->toBe(Signature::build(['tok_1', 'customer', 'A', 'B', 'USD', '100.00', 'Widget', 'EG', 'a', 'c'], goldenV2()['hashToken']))
            ->and($result)->toBe([
                'requiresAuthentication' => false, 'invoiceId' => 11, 'invoiceNumber' => 'INV-11', 'amount' => 100,
                'currency' => 'USD', 'paidStatus' => 'PAID', 'cardToken' => 'tok_1',
            ]);
    });

    it('needs no name and no address', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_PAID, 201));

        $client->cards->charge(CHARGE_BASE);

        expect($transport->lastBody())->not->toHaveKeys(['first_name', 'last_name', 'country', 'address', 'city']);
    });
});

describe('the device and 3-D Secure fields', function (): void {
    it('signs them in GetPayIn\'s order after city and the state block, then items', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_PAID, 201));

        $client->cards->charge([
            'cardToken' => 'tok_1', 'initiator' => 'customer', 'currency' => 'USD', 'price' => '5', 'product' => 'P',
            'country' => 'US', 'address' => 'a', 'city' => 'c', 'usState' => 'NY', 'postalCode' => '10001',
            'cvv' => '123', 'customerIp' => '203.0.113.7', 'userAgent' => 'UA', 'deviceFingerprintId' => 'fp',
            'authenticationReturnUrl' => 'https://x.example/r', 'authenticationChallenge' => 'mandate', 'authenticationReferenceId' => 'ref',
        ]);

        expect($transport->lastBody()['signature'])->toBe(Signature::build([
            'tok_1', 'customer', 'USD', '5', 'P', 'US', 'a', 'c', 'NY', '10001', '123', '203.0.113.7', 'UA', 'fp', 'https://x.example/r', 'mandate', 'ref',
        ], goldenV2()['hashToken']));
    });

    it('sends items with no price, product or currency, signed last', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_PAID, 201));

        $client->cards->charge(['cardToken' => 't', 'initiator' => 'merchant', 'items' => [['productId' => 'p1', 'quantity' => 3]]]);
        $body = $transport->lastBody();

        expect($body['items'])->toBe([['product_id' => 'p1', 'quantity' => 3]])
            ->and($body)->not->toHaveKeys(['price', 'product', 'currency'])
            ->and($body['signature'])->toBe(Signature::build(['t', 'merchant', 'p1', '3'], goldenV2()['hashToken']));
    });

    it('refuses price and product next to items, and needs them without', function (): void {
        [$client] = chargeClient(recordsAnswer([]));
        $items = [['productId' => 'p1', 'quantity' => 1]];
        $fieldOf = static function (array $params) use ($client): string {
            try {
                $client->cards->charge($params);
            } catch (PaylinkValidationException $error) {
                return $error->field;
            }

            return 'none';
        };

        expect($fieldOf(['cardToken' => 't', 'initiator' => 'merchant', 'items' => $items, 'price' => 5]))->toBe('price')
            ->and($fieldOf(['cardToken' => 't', 'initiator' => 'merchant', 'items' => $items, 'product' => 'x']))->toBe('product')
            ->and($fieldOf(['cardToken' => 't', 'initiator' => 'merchant', 'currency' => 'USD']))->toBe('price');
    });

    it('refuses a security code that is not 3 or 4 digits without repeating it', function (string $cvv): void {
        [$client] = chargeClient(recordsAnswer([]));

        try {
            $client->cards->charge([...CHARGE_BASE, 'cvv' => $cvv]);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe('cvv')
                ->and($error->getMessage())->not->toContain($cvv);
        }
    })->with(['12', '12345', 'abcd', '12 3']);

    it('refuses a return url without a reference id, and the reverse, and points at setup', function (array $fields, string $field): void {
        [$client, $transport] = chargeClient(recordsAnswer([]));

        try {
            $client->cards->charge([...CHARGE_BASE, ...$fields]);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe($field)
                ->and($error->getMessage())->toContain('cards->setupAuthentication')
                ->and($transport->requests)->toBeEmpty();
        }
    })->with([
        'a return url alone' => [['authenticationReturnUrl' => 'https://x.example/r'], 'authenticationReferenceId'],
        'a reference alone' => [['authenticationReferenceId' => 'ref'], 'authenticationReturnUrl'],
    ]);

    it('refuses an unknown challenge preference', function (): void {
        [$client] = chargeClient(recordsAnswer([]));

        expect(fn () => $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH, 'authenticationChallenge' => 'always']))->toThrow(PaylinkValidationException::class);
    });
});

describe('asking for 3-D Secure', function (): void {
    it('returns the challenge as a result, not an error, on a 202', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_CHALLENGE, 202));

        $result = $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH], 'k');

        expect($result)->toBe([
            'requiresAuthentication' => true, 'invoiceId' => 12, 'cardToken' => 'tok_1', 'stepUpUrl' => 'https://issuer.example/stepup',
            'accessToken' => 'jwt.value', 'authenticationTransactionId' => 'txn_8841', 'message' => 'The issuer needs the payer to authenticate.',
        ])->and($transport->requests)->toHaveCount(1);
    });

    it('returns the paid result when the issuer did not challenge', function (): void {
        [$client] = chargeClient(recordsAnswer(CHARGE_PAID, 201));

        expect($client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH])['requiresAuthentication'])->toBeFalse();
    });

    it('is not retried after a 202 and never replays a charge without a key', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_CHALLENGE, 202), recordsAnswer(CHARGE_PAID, 201));

        $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH]);

        expect($transport->requests)->toHaveCount(1);
    });

    it('keeps the unknown-outcome wording on a 202 that names no step, and appends GetPayIn\'s message', function (): void {
        [$client] = chargeClient(recordsAnswer(['success' => false, 'message' => 'Something else.'], 202));

        try {
            $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH]);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe(202)
                ->and($error->getMessage())->toContain('outcome is unknown')->toContain('may have gone through')
                ->and($error->getMessage())->toEndWith('Something else.');
        }
    });

    it('throws an authentication step that came back without its details', function (): void {
        [$client] = chargeClient(recordsAnswer(['success' => false, 'status' => 'requires_authentication'], 202));

        expect(fn () => $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH]))
            ->toThrow(PaylinkChargeUnconfirmedException::class, 'asked for authentication but came back without its details');
    });

    it('does not turn a 202 answer into a failure on its own', function (): void {
        [$client] = chargeClient(recordsAnswer(CHARGE_CHALLENGE, 202));

        expect(fn () => $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH]))->not->toThrow(PaylinkApiException::class);
    });
});

describe('failures', function (): void {
    it('throws PaylinkApiException for a declined charge with the reason and no invoice id', function (): void {
        [$client] = chargeClient(recordsAnswer(['success' => false, 'message' => 'Card declined by the issuer.', 'reason_code' => 'DECLINED'], 422));

        try {
            $client->cards->charge(CHARGE_BASE);
            $this->fail('A PaylinkApiException was expected.');
        } catch (PaylinkApiException $error) {
            expect($error->status)->toBe(422)
                ->and($error->getMessage())->toBe('Card declined by the issuer.')
                ->and($error->raw['reason_code'])->toBe('DECLINED')
                ->and(json_encode($error->raw))->not->toContain('invoice_id');
        }
    });

    it('maps a reused key with a different request to PaylinkIdempotencyKeyException', function (): void {
        [$client] = chargeClient(recordsAnswer(['success' => false, 'errors' => ['idempotency_key' => ['This Idempotency-Key was already used for a different request.']]], 422));

        expect(fn () => $client->cards->charge(CHARGE_BASE, 'k'))->toThrow(PaylinkIdempotencyKeyException::class);
    });

    it('maps the already-submitted answer to its own exception and never retries it', function (): void {
        $message = 'This charge was already submitted with the same idempotency key.';
        [$client, $transport] = chargeClient(recordsAnswer(['success' => false, 'message' => $message], 422), recordsAnswer(CHARGE_PAID, 201));

        try {
            $client->cards->charge(CHARGE_BASE, 'k');
            $this->fail('A PaylinkChargeAlreadySubmittedException was expected.');
        } catch (PaylinkChargeAlreadySubmittedException $error) {
            expect($error)->toBeInstanceOf(PaylinkApiException::class)
                ->and($error->status)->toBe(422)
                ->and($error->getMessage())->toBe($message)
                ->and($transport->requests)->toHaveCount(1);
        }
    });

    it('keeps a decline that has field errors a plain PaylinkApiException', function (): void {
        [$client] = chargeClient(recordsAnswer(['success' => false, 'message' => 'This charge was already submitted with the same idempotency key.', 'errors' => ['card_token' => ['Invalid.']]], 422));

        try {
            $client->cards->charge(CHARGE_BASE, 'k');
            $this->fail('A PaylinkApiException was expected.');
        } catch (PaylinkApiException $error) {
            expect($error)->not->toBeInstanceOf(PaylinkChargeAlreadySubmittedException::class);
        }
    });

    it('reuses the caller key when it retries after a 5xx', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(['success' => false], 503), recordsAnswer(CHARGE_PAID, 201));

        $client->cards->charge(CHARGE_BASE, 'charge-1');

        expect(array_column(array_column($transport->requests, 'headers'), 'Idempotency-Key'))->toBe(['charge-1', 'charge-1']);
    });

    it('does not retry a charge that has no key', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(['success' => false], 503), recordsAnswer(CHARGE_PAID, 201));

        expect(fn () => $client->cards->charge(CHARGE_BASE))->toThrow(PaylinkApiException::class)
            ->and($transport->requests)->toHaveCount(1);
    });
});

describe('setupAuthentication and completeAuthentication', function (): void {
    it('maps the setup answer and signs both versions', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(['success' => true, 'data' => [
            'card_token' => 'tok_1', 'reference_id' => 'ref_9', 'access_token' => 'jwt', 'device_data_collection_url' => 'https://issuer.example/ddc',
        ]]));

        $result = $client->cards->setupAuthentication(['cardToken' => 'tok_1', 'reference' => 'my-ref']);

        expect($result)->toBe(['cardToken' => 'tok_1', 'referenceId' => 'ref_9', 'accessToken' => 'jwt', 'deviceDataCollectionUrl' => 'https://issuer.example/ddc'])
            ->and($transport->lastRequest()['url'])->toBe('https://api.test/api/v2/integration/tokens/authentication/setup')
            ->and($transport->lastBody())->toHaveKeys(['signature', 'signature_v2']);
    });

    it('completes the charge and returns the paid result', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_PAID));

        $result = $client->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_8841']);

        expect($result['requiresAuthentication'])->toBeFalse()
            ->and($result['invoiceId'])->toBe(11)
            ->and($transport->lastRequest()['url'])->toBe('https://api.test/api/v2/integration/tokens/authentication/complete')
            ->and($transport->lastBody()['signature'])->toBe(Signature::build(['tok_1', '12', 'txn_8841'], goldenV2()['hashToken']));
    });

    it('throws a failed authentication as a 422 PaylinkApiException and never retries it', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(['success' => false, 'message' => 'Authentication failed.'], 422), recordsAnswer(CHARGE_PAID));

        expect(fn () => $client->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_8841']))->toThrow(PaylinkApiException::class, 'Authentication failed.')
            ->and($transport->requests)->toHaveCount(1);
    });
});

it('sends no key and makes one request after a 502 on the card calls that honor none', function (string $name, Closure $call): void {
    [$client, $transport] = chargeClient(recordsAnswer(['success' => false], 502), recordsAnswer(['success' => true, 'data' => []]));

    expect(fn () => $call($client))->toThrow(PaylinkApiException::class)
        ->and($transport->requests)->toHaveCount(1)
        ->and($transport->requests[0]['headers'])->not->toHaveKey('Idempotency-Key');
})->with([
    'setupAuthentication' => ['setupAuthentication', fn (PaylinkClient $c) => $c->cards->setupAuthentication(['cardToken' => 't'])],
    'completeAuthentication' => ['completeAuthentication', fn (PaylinkClient $c) => $c->cards->completeAuthentication(['cardToken' => 't', 'invoiceId' => 1, 'authenticationTransactionId' => 'x'])],
    'revoke' => ['revoke', fn (PaylinkClient $c) => $c->cards->revoke(['cardToken' => 't'])],
    'createTokenization' => ['createTokenization', fn (PaylinkClient $c) => $c->cards->createTokenization(['firstName' => 'A', 'lastName' => 'B'])],
]);

/**
 * A 2xx answer to a charge whose body is not a JSON object leaves the outcome
 * unknown: the charge may have gone through. It is raised as an unconfirmed
 * charge with the real status and never retried.
 */
describe('a 2xx answer that is not a JSON object', function (): void {
    $bodies = [
        'html' => ['<html>ok</html>', 200],
        'empty' => ['', 201],
        'a list' => ['[1,2]', 200],
        'a string' => ['"done"', 200],
        'an envelope without data' => ['{"success":true}', 200],
        'an accepted 202 with no JSON' => ['<html>ok</html>', 202],
    ];

    it('throws PaylinkChargeUnconfirmedException from cards->charge with the real status and never retries it', function (string $body, int $status): void {
        [$client, $transport] = chargeClient(new Response($status, $body), recordsAnswer(CHARGE_PAID, 201));

        try {
            $client->cards->charge(CHARGE_BASE, 'key-1');
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe($status)
                ->and($error->getMessage())->toContain('outcome')->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with($bodies);

    it('throws PaylinkChargeUnconfirmedException from completeAuthentication with the real status', function (string $body, int $status): void {
        [$client, $transport] = chargeClient(new Response($status, $body), recordsAnswer(CHARGE_PAID, 201));

        try {
            $client->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_8841']);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe($status)
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with(array_slice($bodies, 0, 4));
});

/**
 * A charge answer that is accepted as JSON but carries no usable result leaves
 * the outcome unknown: it throws an unconfirmed charge with the real status,
 * never a completed charge with zero values or a plain error.
 */
describe('a charge answer without a usable result', function (): void {
    $thrown = function (string $body, int $status): PaylinkChargeUnconfirmedException {
        [$client, $transport] = chargeClient(new Response($status, $body), recordsAnswer(CHARGE_PAID, 201));

        try {
            $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH], 'key-1');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($transport->requests)->toHaveCount(1);

            return $error;
        }

        throw new RuntimeException('A PaylinkChargeUnconfirmedException was expected.');
    };

    it('throws for a 202 success with an empty, list or non-array data', function (string $data) use ($thrown): void {
        $error = $thrown('{"success":true,"data":' . $data . '}', 202);

        expect($error->status)->toBe(202);
    })->with([
        'an empty array' => '[]',
        'an empty object' => '{}',
        'a list' => '[1,2]',
        'a string' => '"x"',
        'a number' => '7',
        'null' => 'null',
        'an object missing fields' => '{"invoice_id":1}',
    ]);

    it('throws for a step-up request with empty data or no data, with the real status', function (string $body) use ($thrown): void {
        $error = $thrown($body, 202);

        expect($error->status)->toBe(202);
    })->with([
        'empty data' => '{"status":"requires_authentication","success":false,"data":[]}',
        'an empty object' => '{"status":"requires_authentication","success":false,"data":{}}',
        'no data' => '{"status":"requires_authentication","success":false}',
        'a list' => '{"status":"requires_authentication","success":false,"data":[1]}',
    ]);

    it('carries the real status when success is missing or not true', function (int $status, string $success) use ($thrown): void {
        $body = json_encode(['data' => CHARGE_PAID['data']] + ($success === '' ? [] : ['success' => json_decode($success)]));
        $error = $thrown((string) $body, $status);

        expect($error->status)->toBe($status)
            ->and($error->getMessage())->toContain((string) $status);

        if ($status !== 202) {
            expect($error->getMessage())->not->toContain('202');
        }
    })->with([
        'a 200 with no success' => [200, ''],
        'a 201 with success "no"' => [201, '"no"'],
        'a 202 with success "yes"' => [202, '"yes"'],
        'a 202 with success true' => [202, 'true'],
        'a 200 with success 1' => [200, '1'],
    ]);

    it('throws for a completed charge with a null or non-scalar field, or a step-up request with partial data', function (string $body, int $status) use ($thrown): void {
        $error = $thrown($body, $status);

        expect($error->status)->toBe($status)
            ->and($error->getMessage())->toContain('may have gone through');
    })->with(refusedChargeBodies());

    it('says the step asked for authentication without its details when one of its five details is unusable', function (string $field, mixed $value, bool $absent) use ($thrown): void {
        $data = $absent ? array_diff_key(CHARGE_CHALLENGE['data'], [$field => 1]) : [$field => $value] + CHARGE_CHALLENGE['data'];
        $error = $thrown(json_encode([...CHARGE_CHALLENGE, 'data' => $data]), 202);

        expect($error->status)->toBe(202)
            ->and($error->getMessage())->toContain('asked for authentication but came back without a usable')->toContain("`{$field}`");
    })->with(function (): iterable {
        foreach (array_keys(CHARGE_CHALLENGE['data']) as $field) {
            foreach (['null' => null, 'a list' => [1], 'an object' => ['a' => 1]] as $kind => $value) {
                yield "{$field} {$kind}" => [$field, $value, false];
            }

            yield "{$field} absent" => [$field, null, true];
        }
    });

    it('refuses a step-up request that is not a 202 with success false', function (int $status, bool $success) use ($thrown): void {
        $error = $thrown(json_encode(['success' => $success] + CHARGE_CHALLENGE), $status);

        expect($error->status)->toBe($status);
    })->with([
        'a 200 with success false' => [200, false],
        'a 201 with success false' => [201, false],
        'a 202 with success true' => [202, true],
    ]);

    it('refuses a 202 that carries every field of a paid charge, since a completed charge is only a 201', function () use ($thrown): void {
        $error = $thrown(json_encode(CHARGE_PAID), 202);

        expect($error->status)->toBe(202)
            ->and($error->getMessage())->toContain('may have gone through');
    });

    it('refuses a 200 on completeAuthentication whose success is not true, with the real status, and never retries it', function (array $envelope): void {
        [$client, $transport] = chargeClient(recordsAnswer($envelope, 200), recordsAnswer(CHARGE_PAID, 200));

        try {
            $client->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_8841']);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe(200)
                ->and($error->getMessage())->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with([
        'success missing' => [['data' => CHARGE_PAID['data']]],
        'success a string' => [['success' => '1', 'data' => CHARGE_PAID['data']]],
    ]);

    it('refuses a completed charge whose amount or invoice_id is not a whole number, on charge and completeAuthentication', function (string $call, string $field, mixed $value): void {
        $answer = recordsAnswer(['success' => true, 'data' => [$field => $value] + CHARGE_PAID['data']], 200);
        [$client, $transport] = chargeClient($answer, recordsAnswer(CHARGE_PAID, 200));

        try {
            $call === 'charge'
                ? $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH])
                : $client->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_8841']);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe(200)
                ->and($error->getMessage())->toContain("`{$field}`")->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with(function (): iterable {
        foreach (['charge', 'completeAuthentication'] as $call) {
            foreach (['amount', 'invoice_id'] as $field) {
                foreach (['text' => 'abc', 'a decimal' => '12.5', 'a float with a fraction' => 12.5, 'empty' => '', 'true' => true] as $kind => $value) {
                    yield "{$call} {$field} {$kind}" => [$call, $field, $value];
                }
            }
        }
    });

    it('refuses a step whose invoice_id is not a whole number', function (): void {
        $challenge = ['data' => ['invoice_id' => 'abc'] + CHARGE_CHALLENGE['data']] + CHARGE_CHALLENGE;
        [$client] = chargeClient(recordsAnswer($challenge, 202));

        expect(fn () => $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH]))->toThrow(PaylinkChargeUnconfirmedException::class, '`invoice_id`');
    });

    it('reads a whole number sent as digits or as a float without a fraction', function (mixed $amount, mixed $invoice): void {
        [$client] = chargeClient(recordsAnswer(['success' => true, 'data' => ['amount' => $amount, 'invoice_id' => $invoice] + CHARGE_PAID['data']], 201));

        $result = $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH]);

        expect($result['amount'])->toBe(10000)->and($result['invoiceId'])->toBe(11);
    })->with([
        'digits' => ['10000', '11'],
        'floats' => [10000.0, 11.0],
    ]);

    it('refuses a 202 on completeAuthentication even with every field of a paid charge, and never retries it', function (): void {
        [$client, $transport] = chargeClient(recordsAnswer(CHARGE_PAID, 202), recordsAnswer(CHARGE_PAID, 200));

        try {
            $client->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_8841']);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe(202)
                ->and($error->getMessage())->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    });

    it('raises no PHP warning for any refused answer', function (): void {
        $warnings = [];
        $thrownCount = 0;
        set_error_handler(function (int $no, string $text) use (&$warnings): bool {
            $warnings[] = $text;

            return true;
        });

        try {
            foreach (refusedChargeBodies() as $name => [$body, $status]) {
                [$client] = chargeClient(new Response($status, $body));

                try {
                    $client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH]);
                } catch (PaylinkChargeUnconfirmedException) {
                    $thrownCount++;
                }
            }
        } finally {
            restore_error_handler();
        }

        expect($warnings)->toBe([])
            ->and($thrownCount)->toBe(count(refusedChargeBodies()));
    });

    it('reads amount as an integer in hundredths of the major unit, the same value that was sent back', function (): void {
        $data = ['amount' => 10000] + CHARGE_PAID['data'];
        [$client] = chargeClient(recordsAnswer(['success' => true, 'data' => $data], 201), recordsAnswer(['success' => true, 'data' => $data]));

        expect($client->cards->charge(CHARGE_BASE, 'k')['amount'])->toBe(10000)
            ->and($client->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_8841'])['amount'])->toBe(10000);
    });

    it('still returns a completed charge and a step-up request', function (): void {
        [$client] = chargeClient(recordsAnswer(CHARGE_PAID, 201), recordsAnswer(CHARGE_CHALLENGE, 202));

        expect($client->cards->charge(CHARGE_BASE, 'k')['requiresAuthentication'])->toBeFalse()
            ->and($client->cards->charge([...CHARGE_BASE, ...CHARGE_AUTH])['requiresAuthentication'])->toBeTrue();
    });
});
