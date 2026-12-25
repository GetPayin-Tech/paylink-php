<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Resources;

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Exceptions\PaylinkConflictException;
use GetPayin\Paylink\Core\Exceptions\PaylinkIdempotencyKeyException;
use GetPayin\Paylink\Core\Exceptions\PaylinkNotFoundException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Internal\RecordClient;
use GetPayin\Paylink\Core\Internal\RecordWire;
use GetPayin\Paylink\Core\PaylinkClient;

/**
 * The `customers` resource: your saved customers. List, create, retrieve,
 * update and delete them, and read their payment statistics. Every call is
 * signed with version 2 only, so the integration must send `signature_v2`, which
 * this SDK always does. Reached via {@see PaylinkClient::$customers}.
 *
 * A customer that does not exist for your integration throws
 * {@see PaylinkNotFoundException}. A delete is refused with
 * {@see PaylinkConflictException} while the customer has pay requests. A
 * rejected field, an email another customer already has (deleted customers
 * count), or an `externalReference` another customer already has, is a 422
 * `PaylinkApiException` whose `errors` name the field.
 *
 * Start a payment for a customer by passing its `id` as `customerId` to
 * `invoices->create`.
 *
 * @phpstan-type Customer array{id: string, displayName: string|null, firstName: string|null, lastName: string|null, contactName: string|null, email: string|null, phone: string|null, website: string|null, vatNumber: string|null, currency: string|null, externalReference: string|null, createdAt: string|null, updatedAt: string|null}
 * @phpstan-type Money array{currency: string, amount: int}
 * @phpstan-type Range array{from: string|null, to: string|null, timezone: string}
 */
final class Customers
{
    private readonly RecordClient $records;

    public function __construct(Config $config, RequestExecutor $http)
    {
        $this->records = new RecordClient($config, $http, 'customers', 'customer');
    }

    /**
     * List customers, 20 to a page, oldest first (`GET /api/v2/integration/customers`).
     * `$params` takes `page` (from 1), `search` (a partial match on the display
     * name, email or phone) and `externalReference` (an exact match). `meta`
     * carries the paging details.
     *
     * @param  array<string, mixed>  $params
     * @return array{data: array<int, Customer>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public function list(array $params = []): array
    {
        return RecordWire::page($this->records->list($params), $this->toCustomer(...));
    }

    /**
     * Create a customer (`POST /api/v2/integration/customers`). `$params` takes
     * `firstName` and `lastName` (letters and spaces only, 95 characters at most)
     * and optionally `displayName` (defaults to the two names), `contactName`,
     * `email` (may belong to one customer of yours, deleted customers included),
     * `phone`, `website`, `vatNumber`, `currency` (defaults to your account
     * currency) and `externalReference` (your own id, unique among your
     * customers).
     *
     * Pass `$idempotencyKey` to make a retry of your own safe: the same key with
     * the same request returns the first customer, and with a different request it
     * is refused with {@see PaylinkIdempotencyKeyException}. Without one the SDK
     * makes a key for the call and reuses it when it retries after a timeout or a
     * 5xx.
     *
     * @param  array<string, mixed>  $params
     * @return Customer
     */
    public function create(array $params, ?string $idempotencyKey = null): array
    {
        return $this->toCustomer($this->records->create($this->writeFields($params), $idempotencyKey));
    }

    /**
     * Read one customer (`GET /api/v2/integration/customers/{id}`).
     *
     * @return Customer
     */
    public function retrieve(string $id): array
    {
        return $this->toCustomer($this->records->retrieve($id));
    }

    /**
     * Change some fields of a customer (`PATCH /api/v2/integration/customers/{id}`).
     * Send at least one of the create fields; the others keep their values. Send an
     * optional field as an empty string to clear it; an empty `displayName` or
     * `currency` is ignored. Never retried.
     *
     * @param  array<string, mixed>  $params
     * @return Customer
     */
    public function update(string $id, array $params): array
    {
        $fields = $this->writeFields($params);

        if ($fields === []) {
            throw new PaylinkValidationException(
                'Send at least one of displayName, firstName, lastName, contactName, email, phone, website, vatNumber, currency or externalReference.',
                'fields',
            );
        }

        return $this->toCustomer($this->records->update($id, $fields));
    }

    /**
     * Delete a customer (`DELETE /api/v2/integration/customers/{id}`). Refused with
     * a 409 while the customer has pay requests. Never retried.
     *
     * @return array{deleted: bool}
     */
    public function delete(string $id): array
    {
        return ['deleted' => ($this->records->remove($id)['deleted'] ?? false) === true];
    }

    /**
     * How many customers you have, how many were added in the range and how many
     * of them paid in it; with `granularity`, the same for each period
     * (`GET /api/v2/integration/customers/stats`).
     *
     * @param  array<string, mixed>  $params
     * @return array{range: Range, customers: int, added: int, paying: int, series?: array<int, array{periodStart: string, added: int, paying: int}>}
     */
    public function stats(array $params = []): array
    {
        $data = $this->records->stats($params);
        $series = RecordWire::series($data['series'] ?? null, static fn (array $entry): array => [
            'periodStart' => (string) $entry['period_start'],
            'added' => (int) $entry['added'],
            'paying' => (int) $entry['paying'],
        ]);

        return [
            'range' => RecordWire::range($this->arrayOf($data['range'] ?? null)),
            'customers' => (int) ($data['customers'] ?? 0),
            'added' => (int) ($data['added'] ?? 0),
            'paying' => (int) ($data['paying'] ?? 0),
            ...($series === null ? [] : ['series' => $series]),
        ];
    }

    /**
     * The payments of one customer over the range: how many, what was paid and
     * refunded per currency in minor units, the last payment day and the pay
     * requests still open (`GET /api/v2/integration/customers/{id}/stats`).
     *
     * @param  array<string, mixed>  $params
     * @return array{range: Range, paymentsCount: int, paid: array<int, Money>, refunded: array<int, Money>, lastPaymentAt: string|null, openPayRequests: int, series?: array<int, array{periodStart: string, paymentsCount: int, paid: array<int, Money>, refunded: array<int, Money>}>}
     */
    public function retrieveStats(string $id, array $params = []): array
    {
        $data = $this->records->statsOf($id, $params);
        $series = RecordWire::series($data['series'] ?? null, static fn (array $entry): array => [
            'periodStart' => (string) $entry['period_start'],
            'paymentsCount' => (int) $entry['payments_count'],
            'paid' => RecordWire::money($entry['paid'] ?? null),
            'refunded' => RecordWire::money($entry['refunded'] ?? null),
        ]);

        return [
            'range' => RecordWire::range($this->arrayOf($data['range'] ?? null)),
            'paymentsCount' => (int) ($data['payments_count'] ?? 0),
            'paid' => RecordWire::money($data['paid'] ?? null),
            'refunded' => RecordWire::money($data['refunded'] ?? null),
            'lastPaymentAt' => isset($data['last_payment_at']) ? (string) $data['last_payment_at'] : null,
            'openPayRequests' => (int) ($data['open_pay_requests'] ?? 0),
            ...($series === null ? [] : ['series' => $series]),
        ];
    }

    /**
     * Your customers with the most received payments over the range
     * (`GET /api/v2/integration/customers/top`). `limit` is 1 to 10, default 10.
     *
     * @param  array<string, mixed>  $params
     * @return array{range: Range, limit: int, customers: array<int, array{customer: Customer, paymentsCount: int, paid: array<int, Money>}>}
     */
    public function top(array $params = []): array
    {
        $data = $this->records->top($params);
        $entries = isset($data['customers']) && is_array($data['customers']) ? array_filter($data['customers'], 'is_array') : [];

        return [
            'range' => RecordWire::range($this->arrayOf($data['range'] ?? null)),
            'limit' => (int) ($data['limit'] ?? 0),
            'customers' => array_values(array_map(fn (array $entry): array => [
                'customer' => $this->toCustomer($this->arrayOf($entry['customer'] ?? null)),
                'paymentsCount' => (int) ($entry['payments_count'] ?? 0),
                'paid' => RecordWire::money($entry['paid'] ?? null),
            ], $entries)),
        ];
    }

    /**
     * The write fields on the wire: the ones the caller sent, snake_cased.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function writeFields(array $params): array
    {
        $fields = [
            'display_name' => $params['displayName'] ?? null,
            'first_name' => $params['firstName'] ?? null,
            'last_name' => $params['lastName'] ?? null,
            'contact_name' => $params['contactName'] ?? null,
            'email' => $params['email'] ?? null,
            'phone' => $params['phone'] ?? null,
            'website' => $params['website'] ?? null,
            'vat_number' => $params['vatNumber'] ?? null,
            'currency' => $params['currency'] ?? null,
            'external_reference' => $params['externalReference'] ?? null,
        ];

        return array_filter($fields, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return Customer
     */
    private function toCustomer(array $raw): array
    {
        $text = static fn (string $key): ?string => isset($raw[$key]) ? (string) $raw[$key] : null;

        return [
            'id' => (string) ($raw['id'] ?? ''),
            'displayName' => $text('display_name'),
            'firstName' => $text('first_name'),
            'lastName' => $text('last_name'),
            'contactName' => $text('contact_name'),
            'email' => $text('email'),
            'phone' => $text('phone'),
            'website' => $text('website'),
            'vatNumber' => $text('vat_number'),
            'currency' => $text('currency'),
            'externalReference' => $text('external_reference'),
            'createdAt' => $text('created_at'),
            'updatedAt' => $text('updated_at'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayOf(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
