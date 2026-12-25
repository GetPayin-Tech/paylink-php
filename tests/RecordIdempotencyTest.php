<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Exceptions\PaylinkIdempotencyKeyException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

it('sends the key the caller gave on products and customers creates', function (string $resource, array $params): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => []]));

    $client->{$resource}->create($params, 'my-key-1');

    expect($transport->lastRequest()['headers']['Idempotency-Key'])->toBe('my-key-1');
})->with([
    'products' => ['products', ['name' => 'X', 'price' => 1, 'currency' => 'USD']],
    'customers' => ['customers', ['firstName' => 'A', 'lastName' => 'B']],
]);

it('makes a key when the caller gives none or a blank one', function (?string $given): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => []]));

    $client->products->create(['name' => 'X', 'price' => 1, 'currency' => 'USD'], $given);

    expect($transport->lastRequest()['headers']['Idempotency-Key'])->toMatch(UUID_V4);
})->with([null, '', '   ']);

it('retries a create after a 5xx with the same generated key', function (): void {
    [$client, $transport] = recordsClient(
        recordsAnswer(['success' => false], 503),
        recordsAnswer(['success' => true, 'data' => PRODUCT_RAW], 201),
    );

    $client->products->create(['name' => 'X', 'price' => 1, 'currency' => 'USD']);

    expect($transport->requests)->toHaveCount(2)
        ->and($transport->requests[0]['headers']['Idempotency-Key'])->toBe($transport->requests[1]['headers']['Idempotency-Key'])
        ->and($transport->requests[0]['headers']['Idempotency-Key'])->toMatch(UUID_V4);
});

it('retries a customer create after a timeout with the same generated key', function (): void {
    $transport = new FakeTransport(new PaylinkConnectionException('timed out'), recordsAnswer(['success' => true, 'data' => CUSTOMER_RAW], 201));
    $client = makeClient($transport, 'test_hash_token_abc123');

    $client->customers->create(['firstName' => 'A', 'lastName' => 'B']);

    expect($transport->requests)->toHaveCount(2)
        ->and($transport->requests[0]['headers']['Idempotency-Key'])->toBe($transport->requests[1]['headers']['Idempotency-Key']);
});

it('keeps the caller key across retries', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => false], 503), recordsAnswer(['success' => true, 'data' => []]));

    $client->products->create(['name' => 'X', 'price' => 1, 'currency' => 'USD'], 'mine');

    expect(array_column(array_column($transport->requests, 'headers'), 'Idempotency-Key'))->toBe(['mine', 'mine']);
});

it('makes a new key for each separate call', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => []]), recordsAnswer(['success' => true, 'data' => []]));

    $client->products->create(['name' => 'X', 'price' => 1, 'currency' => 'USD']);
    $client->products->create(['name' => 'X', 'price' => 1, 'currency' => 'USD']);

    expect($transport->requests[0]['headers']['Idempotency-Key'])->not->toBe($transport->requests[1]['headers']['Idempotency-Key']);
});

it('makes no key for update, delete or reads', function (): void {
    [$client, $transport] = recordsClient(
        recordsAnswer(['success' => true, 'data' => []]),
        recordsAnswer(['success' => true, 'data' => ['deleted' => true]]),
        recordsAnswer(['success' => true, 'data' => ['id' => 'p1']]),
    );

    $client->products->update('p1', ['name' => 'X']);
    $client->customers->delete('c1');
    $client->products->retrieve('p1');

    foreach ($transport->requests as $request) {
        expect($request['headers'])->not->toHaveKey('Idempotency-Key');
    }
});

it('maps a reused key with a different body to PaylinkIdempotencyKeyException', function (): void {
    [$client] = recordsClient(recordsAnswer([
        'success' => false, 'message' => 'The given data was invalid.',
        'errors' => ['idempotency_key' => ['This idempotency key was already used for a different request.']],
    ], 422));

    try {
        $client->products->create(['name' => 'Other', 'price' => 2, 'currency' => 'USD'], 'reused');
        $this->fail('A PaylinkIdempotencyKeyException was expected.');
    } catch (PaylinkIdempotencyKeyException $error) {
        expect($error->getMessage())->toBe('This idempotency key was already used for a different request.')
            ->and($error->isIdempotencyKeyRejected())->toBeTrue();
    }
});

it('refuses a key over 64 characters before sending', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer([]));

    expect(fn () => $client->customers->create(['firstName' => 'A', 'lastName' => 'B'], str_repeat('k', 65)))->toThrow(PaylinkValidationException::class)
        ->and($transport->requests)->toBeEmpty();
});
