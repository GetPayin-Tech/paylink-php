<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeAlreadySubmittedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeUnconfirmedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Exceptions\PaylinkException;
use GetPayin\Paylink\Core\Exceptions\PaylinkOutcomeUnknownException;
use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Tests\Support\FakeTransport;

/**
 * Every call under test, as a closure on the client. The charge answer that is
 * accepted is a success on the same transport, so a retry shows as a second
 * request.
 *
 * @return array<string, Closure(PaylinkClient): mixed>
 */
function outcomeCalls(): array
{
    $card = ['firstName' => 'Sam', 'lastName' => 'Smith', 'cardNumber' => '4111111111111111', 'cardExpiryMonth' => '12', 'cardExpiryYear' => '2030', 'country' => 'EG', 'address' => '5 Nile St', 'city' => 'Cairo', 'currencyId' => 1, 'price' => '100.00', 'product' => 'Widget'];
    $charge = ['cardToken' => 'tok_1', 'initiator' => 'customer', 'currency' => 'USD', 'price' => '100.00', 'product' => 'Widget'];

    return [
        'cards->charge' => fn (PaylinkClient $c) => $c->cards->charge($charge, 'key-1'),
        'cards->charge, no key' => fn (PaylinkClient $c) => $c->cards->charge($charge),
        'cards->completeAuthentication' => fn (PaylinkClient $c) => $c->cards->completeAuthentication(['cardToken' => 'tok_1', 'invoiceId' => 12, 'authenticationTransactionId' => 'txn_1']),
        'vcc->charge' => fn (PaylinkClient $c) => $c->vcc->charge($card, 'key-2'),
        'vcc->charge, no key' => fn (PaylinkClient $c) => $c->vcc->charge($card),
        'payments->settle' => fn (PaylinkClient $c) => $c->payments->settle(['invoiceId' => 7, 'amount' => '1.00']),
        'payments->void' => fn (PaylinkClient $c) => $c->payments->void(['invoiceId' => 7]),
        'payments->reverseAuthorization' => fn (PaylinkClient $c) => $c->payments->reverseAuthorization(['invoiceId' => 7]),
        'payments->refund' => fn (PaylinkClient $c) => $c->payments->refund(['invoiceId' => 7, 'amount' => '1.00']),
        'payments->refund, key' => fn (PaylinkClient $c) => $c->payments->refund(['invoiceId' => 7, 'amount' => '1.00'], 'key-3'),
        'payments->checkStatus' => fn (PaylinkClient $c) => $c->payments->checkStatus(['invoiceId' => 7]),
        'products->retrieve' => fn (PaylinkClient $c) => $c->products->retrieve('p1'),
        'products->list' => fn (PaylinkClient $c) => $c->products->list(),
        'customers->retrieve' => fn (PaylinkClient $c) => $c->customers->retrieve('c1'),
    ];
}

/**
 * The calls that may have moved money, by the class their malformed 2xx answer
 * must be thrown as.
 *
 * @param  class-string<PaylinkApiException>  $class
 * @return array<string, array{0: string, 1: class-string<PaylinkApiException>}>
 */
function outcomeCallsFor(string $class, array $names): array
{
    $rows = [];

    foreach ($names as $name) {
        $rows[$name] = [$name, $class];
    }

    return $rows;
}

/**
 * Run a call against a transport that answers `$response`, then a success that
 * must never be reached, and return what was thrown with the request count.
 *
 * @return array{0: PaylinkApiException, 1: int}
 */
function outcomeThrown(string $call, Response $response): array
{
    $transport = new FakeTransport($response, FakeTransport::ok(['invoice_id' => 7, 'paid_status' => 'PAID']));

    try {
        outcomeCalls()[$call](makeClient($transport));
    } catch (PaylinkApiException $error) {
        return [$error, count($transport->requests)];
    }

    throw new RuntimeException("{$call} did not throw.");
}

/**
 * Bodies a 2xx answer can have without being a JSON object that holds a `data`
 * object, with the status they arrive under.
 *
 * @return array<string, array{0: string, 1: int}>
 */
function malformedBodies(): array
{
    return [
        'html 200' => ['<html>proxy</html>', 200],
        'empty 201' => ['', 201],
        'empty object 200' => ['{}', 200],
        'success only 200' => ['{"success":true}', 200],
        'data null 200' => ['{"success":true,"data":null}', 200],
        'data list 200' => ['{"success":true,"data":[]}', 200],
        'data scalar 200' => ['{"success":true,"data":"ok"}', 200],
        'list 200' => ['[1,2]', 200],
        'string 200' => ['"done"', 200],
    ];
}

const OUTCOME_CHARGES = ['cards->charge', 'cards->charge, no key', 'cards->completeAuthentication', 'vcc->charge', 'vcc->charge, no key'];
const OUTCOME_MONEY = ['payments->settle', 'payments->void', 'payments->reverseAuthorization', 'payments->refund', 'payments->refund, key'];
const OUTCOME_READS = ['payments->checkStatus', 'products->retrieve', 'products->list', 'customers->retrieve'];

it('puts both charge exceptions under PaylinkOutcomeUnknownException under PaylinkApiException', function (): void {
    expect(is_subclass_of(PaylinkOutcomeUnknownException::class, PaylinkApiException::class))->toBeTrue()
        ->and(is_subclass_of(PaylinkChargeUnconfirmedException::class, PaylinkOutcomeUnknownException::class))->toBeTrue()
        ->and(is_subclass_of(PaylinkChargeAlreadySubmittedException::class, PaylinkOutcomeUnknownException::class))->toBeTrue()
        ->and(is_subclass_of(PaylinkConnectionException::class, PaylinkApiException::class))->toBeFalse()
        ->and(is_subclass_of(PaylinkConnectionException::class, PaylinkOutcomeUnknownException::class))->toBeFalse();
});

describe('a 2xx answer that is not a JSON object with its data', function (): void {
    it('is a PaylinkChargeUnconfirmedException with the real status on a charge, never retried', function (string $call, string $body, int $status): void {
        [$error, $requests] = outcomeThrown($call, new Response($status, $body));

        expect($error::class)->toBe(PaylinkChargeUnconfirmedException::class)
            ->and($error->status)->toBe($status)
            ->and($error->getMessage())->toContain((string) $status)->toContain('may have gone through')
            ->and($requests)->toBe(1);
    })->with(fn () => (function (): iterable {
        foreach (OUTCOME_CHARGES as $call) {
            foreach (malformedBodies() as $label => [$body, $status]) {
                yield "{$call}, {$label}" => [$call, $body, $status];
            }
        }
    })());

    it('is a PaylinkOutcomeUnknownException with the real status on settle, void, reverse and refund, never retried', function (string $call, string $body, int $status): void {
        [$error, $requests] = outcomeThrown($call, new Response($status, $body));

        expect($error::class)->toBe(PaylinkOutcomeUnknownException::class)
            ->and($error->status)->toBe($status)
            ->and($error->getMessage())->toContain((string) $status)
            ->and($requests)->toBe(1);
    })->with(fn () => (function (): iterable {
        foreach (OUTCOME_MONEY as $call) {
            foreach (malformedBodies() as $label => [$body, $status]) {
                yield "{$call}, {$label}" => [$call, $body, $status];
            }
        }
    })());

    it('is a plain PaylinkApiException with the real status on a read', function (string $call, string $body, int $status): void {
        [$error, $requests] = outcomeThrown($call, new Response($status, $body));

        expect($error::class)->toBe(PaylinkApiException::class)
            ->and($error->status)->toBe($status)
            ->and($error)->not->toBeInstanceOf(PaylinkOutcomeUnknownException::class)
            ->and($requests)->toBe(1);
    })->with(fn () => (function (): iterable {
        foreach (OUTCOME_READS as $call) {
            foreach (malformedBodies() as $label => [$body, $status]) {
                if ($call === 'products->list' && $label === 'data list 200') {
                    continue;
                }

                yield "{$call}, {$label}" => [$call, $body, $status];
            }
        }
    })());
});

/**
 * A 2xx answer that says `success` false is not a decline: GetPayIn's declines
 * are 4xx, so the call may have taken effect.
 *
 * @return array<string, array{0: string, 1: int}>
 */
function successFalseBodies(): array
{
    return [
        'message only 200' => ['{"success":false,"message":"Not done."}', 200],
        'with data 200' => ['{"success":false,"message":"Not done.","data":{"invoice_id":7,"paid_status":"PAID"}}', 200],
        'null data 201' => ['{"success":false,"data":null}', 201],
    ];
}

describe('a 2xx answer with success false', function (): void {
    it('is the unknown-outcome exception of the call, with the real status, never retried', function (string $call, string $class, string $body, int $status): void {
        [$error, $requests] = outcomeThrown($call, new Response($status, $body));

        expect($error::class)->toBe($class)
            ->and($error->status)->toBe($status)
            ->and($error->getMessage())->toContain((string) $status)->toContain('`success` false')->toContain('unknown')
            ->and($requests)->toBe(1);
    })->with(fn () => (function (): iterable {
        foreach ([PaylinkChargeUnconfirmedException::class => OUTCOME_CHARGES, PaylinkOutcomeUnknownException::class => OUTCOME_MONEY] as $class => $calls) {
            foreach ($calls as $call) {
                foreach (successFalseBodies() as $label => [$body, $status]) {
                    yield "{$call}, {$label}" => [$call, $class, $body, $status];
                }
            }
        }
    })());

    it('stays a plain PaylinkApiException on a read', function (string $call): void {
        [$error] = outcomeThrown($call, new Response(200, '{"success":false,"message":"Not done."}'));

        expect($error::class)->toBe(PaylinkApiException::class)->and($error->status)->toBe(200);
    })->with(OUTCOME_READS);
});

/**
 * A complete `data` object for each money call, and the fields GetPayIn always
 * sends for it. `auth_code` and `refund_amount` are always sent but may be null,
 * so they are not required.
 *
 * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
 */
function completeAnswers(): array
{
    $payment = ['invoice_id' => 7, 'paid_status' => 'PAID', 'auth_code' => 'A1'];
    $charge = ['invoice_id' => 7, 'invoice_number' => 'INV-7', 'amount' => 1000, 'currency' => 'USD', 'paid_status' => 'PAID'];

    return [
        'cards->completeAuthentication' => [[...$charge, 'card_token' => 'tok_1'], ['invoice_id', 'invoice_number', 'amount', 'currency', 'paid_status', 'card_token']],
        'vcc->charge' => [$charge, ['invoice_id', 'invoice_number', 'amount', 'currency', 'paid_status']],
        'vcc->charge, no key' => [$charge, ['invoice_id', 'invoice_number', 'amount', 'currency', 'paid_status']],
        'payments->settle' => [$payment, ['invoice_id', 'paid_status']],
        'payments->void' => [$payment, ['invoice_id', 'paid_status']],
        'payments->reverseAuthorization' => [$payment, ['invoice_id', 'paid_status']],
        'payments->refund' => [[...$payment, 'refund_amount' => '1.00'], ['invoice_id', 'paid_status']],
        'payments->refund, key' => [[...$payment, 'refund_amount' => '1.00'], ['invoice_id', 'paid_status']],
    ];
}

describe('a 2xx answer whose data lacks a field GetPayIn always sends', function (): void {
    it('is the unknown-outcome exception of the call, with the real status, never retried, and raises no warning', function (string $call, string $class, string $field, bool $null): void {
        [$data] = completeAnswers()[$call];

        if ($null) {
            $data[$field] = null;
        } else {
            unset($data[$field]);
        }

        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            [$error, $requests] = outcomeThrown($call, new Response(201, (string) json_encode(['success' => true, 'data' => $data])));
        } finally {
            restore_error_handler();
        }

        expect($error::class)->toBe($class)
            ->and($error->status)->toBe(201)
            ->and($error->getMessage())->toContain("`{$field}`")->toContain('unknown')
            ->and($requests)->toBe(1)
            ->and($warnings)->toBe([]);
    })->with(fn () => (function (): iterable {
        foreach (completeAnswers() as $call => [, $fields]) {
            $class = str_starts_with($call, 'payments->') ? PaylinkOutcomeUnknownException::class : PaylinkChargeUnconfirmedException::class;

            foreach ($fields as $field) {
                yield "{$call}, {$field} missing" => [$call, $class, $field, false];
                yield "{$call}, {$field} null" => [$call, $class, $field, true];
            }
        }
    })());

    it('still maps an answer that leaves out auth_code and refund_amount, which stay optional', function (string $call): void {
        $client = makeClient(new FakeTransport(FakeTransport::ok(['invoice_id' => 7, 'paid_status' => 'PAID'])));

        $result = outcomeCalls()[$call]($client);

        expect($result['invoiceId'])->toBe(7)->and($result['authCode'])->toBeNull();
    })->with(['payments->settle', 'payments->void', 'payments->reverseAuthorization', 'payments->refund']);
});

/**
 * A list call answers with a list in `data`, so an envelope whose `data` is a
 * list is a good answer for it and for it alone.
 */
it('accepts a list in data from a list call', function (): void {
    $client = makeClient(new FakeTransport(new Response(200, '{"success":true,"data":[],"meta":{"total":0}}')));

    expect(outcomeCalls()['products->list']($client))->toBeArray();
});

describe('a 202 to cards->charge', function (): void {
    it('stays a result when it asks the payer to authenticate', function (): void {
        $answer = ['success' => false, 'status' => 'requires_authentication', 'message' => 'Authenticate.', 'data' => ['invoice_id' => 12, 'card_token' => 'tok_1', 'step_up_url' => 'https://issuer.example/s', 'access_token' => 'jwt', 'authentication_transaction_id' => 'txn_1']];
        $client = makeClient(new FakeTransport(new Response(202, (string) json_encode($answer))));

        $result = outcomeCalls()['cards->charge']($client);

        expect($result['requiresAuthentication'])->toBeTrue()->and($result['invoiceId'])->toBe(12);
    });

    it('is a PaylinkChargeUnconfirmedException when it is a list, a page or has no status', function (string $body): void {
        [$error, $requests] = outcomeThrown('cards->charge', new Response(202, $body));

        expect($error::class)->toBe(PaylinkChargeUnconfirmedException::class)
            ->and($error->status)->toBe(202)
            ->and($requests)->toBe(1);
    })->with([
        'a list' => ['[]'],
        'a page' => ['<html>x</html>'],
        'an object with no status' => ['{"success":false,"message":"m"}'],
        'success without data' => ['{"success":true}'],
    ]);
});

describe('a connection error', function (): void {
    it('stays a PaylinkConnectionException and is not retried on a call the SDK never replays', function (string $call): void {
        $transport = new FakeTransport(new PaylinkConnectionException('cut off'), FakeTransport::ok(['invoice_id' => 7, 'paid_status' => 'PAID']));

        try {
            outcomeCalls()[$call](makeClient($transport));
            $this->fail('A PaylinkConnectionException was expected.');
        } catch (PaylinkException $error) {
            expect($error::class)->toBe(PaylinkConnectionException::class)
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with(['cards->charge, no key', 'vcc->charge, no key', 'payments->settle', 'payments->void', 'payments->reverseAuthorization', 'payments->refund']);
});

it('keeps the 422 unconfirmed a PaylinkChargeUnconfirmedException and never retries any of the family', function (int $status, array $body, string $class): void {
    [$error, $requests] = outcomeThrown('vcc->charge', FakeTransport::fail($status, $body));

    expect($error)->toBeInstanceOf($class)->toBeInstanceOf(PaylinkOutcomeUnknownException::class)
        ->and($requests)->toBe(1);
})->with([
    'unconfirmed' => [422, ['success' => false, 'message' => 'x', 'unconfirmed' => true], PaylinkChargeUnconfirmedException::class],
    'already submitted' => [422, ['success' => false, 'message' => 'This charge was already submitted with the same idempotency key.'], PaylinkChargeAlreadySubmittedException::class],
]);
