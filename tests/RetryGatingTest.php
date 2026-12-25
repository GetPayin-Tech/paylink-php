<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\RequestOptions;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Core\Resources\Payments;
use GetPayin\Paylink\Tests\Support\FakeTransport;

/**
 * A client whose first answer is a 503 and whose second is a success carrying
 * `$data`, so a retry shows as a second request.
 *
 * @param  array<string, mixed>  $data
 * @return array{0: PaylinkClient, 1: FakeTransport}
 */
function flakyClient(array $data = []): array
{
    $transport = new FakeTransport(FakeTransport::fail(503, ['success' => false, 'message' => 'down']), FakeTransport::ok($data));

    return [makeClient($transport, 'test_hash_token_abc123'), $transport];
}

/**
 * Every call on a resource, as a closure taking the client and an optional key,
 * with the answer a success needs and whether the endpoint honors the key.
 *
 * @return array<string, array{0: Closure(PaylinkClient, ?string): mixed, 1: array<string, mixed>, 2: bool}>
 */
function retryCalls(): array
{
    $invoice = ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.co', 'orderTitle' => 'T', 'orderAmount' => '5', 'currency' => 'USD'];
    $vcc = ['firstName' => 'A', 'lastName' => 'B', 'currencyId' => 1, 'price' => 5, 'product' => 'P', 'cardNumber' => '4111111111111111', 'cardExpiryMonth' => '12', 'cardExpiryYear' => '2030', 'country' => 'EG', 'address' => 'a', 'city' => 'c'];
    $charge = ['cardToken' => 'tok', 'initiator' => 'merchant', 'firstName' => 'A', 'lastName' => 'B', 'currency' => 'USD', 'price' => '5', 'product' => 'P', 'country' => 'EG', 'address' => 'a', 'city' => 'c'];
    $recurring = ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.co', 'orderTitle' => 'T', 'orderAmount' => '5', 'currency' => 'USD', 'cadenceInterval' => 'month', 'cadenceCount' => 1, 'consentText' => 'ok'];

    return [
        'invoices.create' => [fn (PaylinkClient $c, ?string $k) => $c->invoices->create($invoice, $k), ['checkout_url' => 'u', 'invoice_id' => 1, 'expires_at' => 'x'], true],
        'vcc.charge' => [fn (PaylinkClient $c, ?string $k) => $c->vcc->charge($vcc, $k), ['invoice_id' => 1, 'invoice_number' => 'n', 'amount' => 1, 'currency' => 'USD', 'paid_status' => 'PAID'], true],
        'cards.charge' => [fn (PaylinkClient $c, ?string $k) => $c->cards->charge($charge, $k), ['invoice_id' => 1, 'invoice_number' => 'n', 'amount' => 1, 'currency' => 'USD', 'paid_status' => 'PAID', 'card_token' => 't'], true],
        'payments.refund' => [fn (PaylinkClient $c, ?string $k) => $c->payments->refund(['invoiceId' => 1, 'amount' => '1'], $k), ['invoice_id' => 1, 'paid_status' => 'REFUNDED'], true],
        'recurring.create' => [fn (PaylinkClient $c, ?string $k) => $c->recurring->create($recurring, $k), ['checkout_url' => 'u', 'mandate_id' => 'm', 'invoice_id' => 1, 'expires_at' => 'x'], true],
    ];
}

it('retries a call whose endpoint honors the key when it carries one, and sends the same key', function (string $name): void {
    [$call, $data] = retryCalls()[$name];
    [$client, $transport] = flakyClient($data);

    $call($client, 'key-1');

    expect($transport->requests)->toHaveCount(2)
        ->and($transport->requests[0]['headers']['Idempotency-Key'])->toBe('key-1')
        ->and($transport->requests[1]['headers']['Idempotency-Key'])->toBe('key-1');
})->with(array_keys(retryCalls()));

it('never retries a call that carries no key', function (string $name): void {
    [$call, $data] = retryCalls()[$name];
    [$client, $transport] = flakyClient($data);

    expect(fn () => $call($client, null))->toThrow(PaylinkApiException::class)
        ->and($transport->requests)->toHaveCount(1)
        ->and($transport->requests[0]['headers'])->not->toHaveKey('Idempotency-Key');
})->with(array_keys(retryCalls()));

it('never retries settle, void, reverse or revoke and sends no key on them', function (string $name, Closure $call): void {
    [$client, $transport] = flakyClient(['invoice_id' => 1, 'paid_status' => 'PAID']);

    expect(fn () => $call($client))->toThrow(PaylinkApiException::class)
        ->and($transport->requests)->toHaveCount(1)
        ->and($transport->requests[0]['headers'])->not->toHaveKey('Idempotency-Key');
})->with([
    'payments.settle' => ['payments.settle', fn (PaylinkClient $c) => $c->payments->settle(['invoiceId' => 1, 'amount' => '1'])],
    'payments.void' => ['payments.void', fn (PaylinkClient $c) => $c->payments->void(['invoiceId' => 1])],
    'payments.reverseAuthorization' => ['payments.reverseAuthorization', fn (PaylinkClient $c) => $c->payments->reverseAuthorization(['invoiceId' => 1])],
    'cards.revoke' => ['cards.revoke', fn (PaylinkClient $c) => $c->cards->revoke(['cardToken' => 't'])],
    'recurring.cancel' => ['recurring.cancel', fn (PaylinkClient $c) => $c->recurring->cancel('M1')],
    'recurring.pause' => ['recurring.pause', fn (PaylinkClient $c) => $c->recurring->pause('M1')],
    'recurring.resume' => ['recurring.resume', fn (PaylinkClient $c) => $c->recurring->resume('M1')],
]);

it('does not accept a key on the calls the API ignores it on', function (string $method): void {
    $parameters = (new ReflectionMethod(Payments::class, $method))->getParameters();

    expect(array_map(static fn (ReflectionParameter $p): string => $p->getName(), $parameters))->toBe(['params']);
})->with(['void', 'settle', 'reverseAuthorization', 'checkStatus']);

it('retries payments.checkStatus, a pure read, without a key', function (): void {
    [$client, $transport] = flakyClient(['invoice_id' => 1, 'paid_status' => 'PAID']);

    $client->payments->checkStatus(['invoiceId' => 1]);

    expect($transport->requests)->toHaveCount(2)
        ->and($transport->requests[0]['headers'])->not->toHaveKey('Idempotency-Key');
});

it('retries recurring.status, a GET', function (): void {
    [$client, $transport] = flakyClient(['mandate_id' => 'M1', 'status' => 'active', 'amount' => 1, 'completed_cycles' => 0]);

    $client->recurring->status('M1');

    expect($transport->requests)->toHaveCount(2);
});

describe('the idempotency key', function (): void {
    it('is refused before anything is sent when it is not usable', function (string $key): void {
        $transport = new FakeTransport(FakeTransport::ok([]));

        expect(fn () => makeExecutor($transport)->execute(new RequestOptions('POST', '/x', body: [], idempotencyKey: $key)))->toThrow(PaylinkValidationException::class)
            ->and($transport->requests)->toBeEmpty();
    })->with([
        'a space at the start' => [' key'],
        'a space at the end' => ['key '],
        'a tab' => ["a\tb"],
        'a newline' => ["a\nb"],
        'a trailing newline' => ["key\n"],
        'a non-ASCII character' => ["caf\u{00E9}"],
        'more than 64 characters' => [str_repeat('a', 65)],
    ]);

    it('is accepted at 64 characters and with a space between visible characters', function (string $key): void {
        $transport = new FakeTransport(FakeTransport::ok(['ok' => 1]));

        makeExecutor($transport)->execute(new RequestOptions('POST', '/x', body: [], idempotencyKey: $key));

        expect($transport->lastRequest()['headers']['Idempotency-Key'])->toBe($key);
    })->with([[str_repeat('a', 64)], ['order 1234'], ['~!@#$%^&*()']]);

    it('names the idempotencyKey field when it is refused', function (): void {
        try {
            makeExecutor(new FakeTransport)->execute(new RequestOptions('POST', '/x', body: [], idempotencyKey: str_repeat('a', 65)));
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe('idempotencyKey');

            return;
        }

        $this->fail('A PaylinkValidationException was expected.');
    });

    it('is not sent and does not make a retry safe when blank', function (string $key): void {
        $transport = new FakeTransport(FakeTransport::fail(503, ['success' => false]), FakeTransport::ok(['ok' => 1]));

        expect(fn () => makeExecutor($transport)->execute(new RequestOptions('POST', '/x', body: [], idempotencyKey: $key)))->toThrow(PaylinkApiException::class)
            ->and($transport->requests)->toHaveCount(1)
            ->and($transport->requests[0]['headers'])->not->toHaveKey('Idempotency-Key');
    })->with(['an empty key' => [''], 'spaces only' => ['   ']]);
});
