<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkConflictException;
use GetPayin\Paylink\Core\Exceptions\PaylinkNotFoundException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;

const CUSTOMER_RAW = [
    'id' => 'c9d8e7f6a5b4', 'display_name' => 'Jane Doe', 'first_name' => 'Jane', 'last_name' => 'Doe', 'contact_name' => null,
    'email' => 'jane@example.com', 'phone' => '+201000000000', 'website' => null, 'vat_number' => null, 'currency' => 'EGP',
    'external_reference' => 'cust-7', 'created_at' => '2026-12-24T10:00:00Z', 'updated_at' => '2026-12-24T11:00:00Z',
];

const CUSTOMER_MAPPED = [
    'id' => 'c9d8e7f6a5b4', 'displayName' => 'Jane Doe', 'firstName' => 'Jane', 'lastName' => 'Doe', 'contactName' => null,
    'email' => 'jane@example.com', 'phone' => '+201000000000', 'website' => null, 'vatNumber' => null, 'currency' => 'EGP',
    'externalReference' => 'cust-7', 'createdAt' => '2026-12-24T10:00:00Z', 'updatedAt' => '2026-12-24T11:00:00Z',
];

it('lists a page of customers with its meta', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => [CUSTOMER_RAW], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 1]]));

    $page = $client->customers->list(['search' => 'jane', 'externalReference' => 'cust-7']);

    expect($page['data'])->toBe([CUSTOMER_MAPPED])
        ->and($page['meta'])->toBe(['currentPage' => 1, 'lastPage' => 1, 'perPage' => 20, 'total' => 1])
        ->and(queryOf($transport->lastRequest()['url']))->toMatchArray(['search' => 'jane', 'external_reference' => 'cust-7']);
});

it('creates a customer from camelCase fields and maps the answer', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => CUSTOMER_RAW], 201));

    $customer = $client->customers->create(['firstName' => 'Jane', 'lastName' => 'Doe', 'email' => 'jane@example.com', 'vatNumber' => 'V1', 'externalReference' => 'cust-7']);
    $body = $transport->lastBody();

    expect($customer)->toBe(CUSTOMER_MAPPED)
        ->and($transport->lastRequest()['url'])->toBe('https://api.test/api/v2/integration/customers')
        ->and($body)->toMatchArray(['first_name' => 'Jane', 'last_name' => 'Doe', 'vat_number' => 'V1', 'external_reference' => 'cust-7'])
        ->and($body)->not->toHaveKey('signature');
});

it('refuses an update with no field', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer([]));

    expect(fn () => $client->customers->update('c1', []))->toThrow(PaylinkValidationException::class)
        ->and($transport->requests)->toBeEmpty();
});

it('updates with PATCH and deletes with DELETE', function (): void {
    [$client, $transport] = recordsClient(
        recordsAnswer(['success' => true, 'data' => CUSTOMER_RAW]),
        recordsAnswer(['success' => true, 'data' => ['deleted' => true]]),
    );

    $client->customers->update('c9d8e7f6a5b4', ['phone' => '']);

    expect($transport->lastRequest()['method'])->toBe('PATCH')
        ->and($transport->lastBody()['phone'])->toBe('');

    expect($client->customers->delete('c9d8e7f6a5b4'))->toBe(['deleted' => true])
        ->and($transport->lastRequest()['method'])->toBe('DELETE');
});

it('maps 404, 409 and 422', function (): void {
    [$client] = recordsClient(
        recordsAnswer(['success' => false, 'message' => 'Customer not found.'], 404),
        recordsAnswer(['success' => false, 'message' => 'This customer has pay requests.'], 409),
        recordsAnswer(['success' => false, 'message' => 'Invalid.', 'errors' => ['email' => ['Taken.']]], 422),
    );

    expect(fn () => $client->customers->retrieve('x'))->toThrow(PaylinkNotFoundException::class, 'Customer not found.')
        ->and(fn () => $client->customers->delete('x'))->toThrow(PaylinkConflictException::class, 'This customer has pay requests.')
        ->and(fn () => $client->customers->create(['firstName' => 'A', 'lastName' => 'B']))->toThrow(PaylinkApiException::class, 'Invalid.');
});

it('maps stats with a series', function (): void {
    [$client] = recordsClient(recordsAnswer(['success' => true, 'data' => [
        'range' => ['from' => null, 'to' => null, 'timezone' => 'UTC'], 'customers' => 10, 'added' => 4, 'paying' => 3,
        'series' => [['period_start' => '2026-12-01', 'added' => 4, 'paying' => 3]],
    ]]));

    expect($client->customers->stats())->toBe([
        'range' => ['from' => null, 'to' => null, 'timezone' => 'UTC'], 'customers' => 10, 'added' => 4, 'paying' => 3,
        'series' => [['periodStart' => '2026-12-01', 'added' => 4, 'paying' => 3]],
    ]);
});

it('maps one customer stats with money kept per currency', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => [
        'range' => ['from' => null, 'to' => null, 'timezone' => 'UTC'], 'payments_count' => 5,
        'paid' => [['currency' => 'USD', 'amount' => 5000], ['currency' => 'EGP', 'amount' => 1]],
        'refunded' => [['currency' => 'USD', 'amount' => 500]], 'last_payment_at' => '2026-12-20', 'open_pay_requests' => 2,
    ]]));

    $stats = $client->customers->retrieveStats('c9d8e7f6a5b4');

    expect($stats['paymentsCount'])->toBe(5)
        ->and($stats['paid'])->toBe([['currency' => 'USD', 'amount' => 5000], ['currency' => 'EGP', 'amount' => 1]])
        ->and($stats['refunded'])->toBe([['currency' => 'USD', 'amount' => 500]])
        ->and($stats['lastPaymentAt'])->toBe('2026-12-20')
        ->and($stats['openPayRequests'])->toBe(2)
        ->and(parse_url($transport->lastRequest()['url'], PHP_URL_PATH))->toBe('/api/v2/integration/customers/c9d8e7f6a5b4/stats');
});

it('maps the top list with each customer in full', function (): void {
    [$client] = recordsClient(recordsAnswer(['success' => true, 'data' => [
        'range' => ['from' => null, 'to' => null, 'timezone' => 'UTC'], 'limit' => 5,
        'customers' => [['customer' => CUSTOMER_RAW, 'payments_count' => 8, 'paid' => [['currency' => 'EGP', 'amount' => 900]]]],
    ]]));

    $top = $client->customers->top(['limit' => 5]);

    expect($top['customers'][0])->toBe(['customer' => CUSTOMER_MAPPED, 'paymentsCount' => 8, 'paid' => [['currency' => 'EGP', 'amount' => 900]]]);
});
