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
 * The `products` resource: your saved products. List, create, retrieve, update
 * and delete them, and read their sales statistics. Every call is signed with
 * version 2 only, so the integration must send `signature_v2`, which this SDK
 * always does. Reached via {@see PaylinkClient::$products}.
 *
 * A product that does not exist for your integration throws
 * {@see PaylinkNotFoundException}. A delete is refused with
 * {@see PaylinkConflictException} while a pay request or an estimate still uses
 * the product. A rejected field, or an `externalReference` another product
 * already has, is a 422 `PaylinkApiException` whose `errors` name the field.
 *
 * Charge a product by passing its `id` in the `items` of a payment. `price` is an
 * integer in hundredths of the major unit: `12345` is 123.45, and it is never
 * converted.
 *
 * @phpstan-type Product array{id: string, name: string, description: string|null, price: int, currency: string|null, unit: string|null, images: array<int, string>, externalReference: string|null, createdAt: string|null, updatedAt: string|null}
 * @phpstan-type Money array{currency: string, amount: int}
 * @phpstan-type Range array{from: string|null, to: string|null, timezone: string}
 */
final class Products
{
    private const MAX_PRICE = 999_999_999_999;

    private const MAX_IMAGES = 8;

    private readonly RecordClient $records;

    public function __construct(Config $config, RequestExecutor $http)
    {
        $this->records = new RecordClient($config, $http, 'products', 'product');
    }

    /**
     * List products, 20 to a page, oldest first (`GET /api/v2/integration/products`).
     * `$params` takes `page` (from 1), `search` (a partial match on the name) and
     * `externalReference` (an exact match). `meta` carries the paging details.
     *
     * @param  array<string, mixed>  $params
     * @return array{data: array<int, Product>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public function list(array $params = []): array
    {
        return RecordWire::page($this->records->list($params), $this->toProduct(...));
    }

    /**
     * Create a product (`POST /api/v2/integration/products`). `$params` takes
     * `name`, `price` (an integer in hundredths of the major unit, 0 to 999999999999), `currency`
     * and optionally `description`, `unit` (the name of one of your units, in any
     * case), `images` (up to 8 HTTPS URLs) and `externalReference` (your own id,
     * unique among your products).
     *
     * Pass `$idempotencyKey` to make a retry of your own safe: the same key with
     * the same request returns the first product, and with a different request it
     * is refused with {@see PaylinkIdempotencyKeyException}. Without one the SDK
     * makes a key for the call and reuses it when it retries after a timeout or a
     * 5xx.
     *
     * @param  array<string, mixed>  $params
     * @return Product
     */
    public function create(array $params, ?string $idempotencyKey = null): array
    {
        $this->assertPrice($params['price'] ?? null);
        $this->assertImages($params['images'] ?? null);

        return $this->toProduct($this->records->create($this->writeFields($params), $idempotencyKey));
    }

    /**
     * Read one product (`GET /api/v2/integration/products/{id}`).
     *
     * @return Product
     */
    public function retrieve(string $id): array
    {
        return $this->toProduct($this->records->retrieve($id));
    }

    /**
     * Change some fields of a product (`PATCH /api/v2/integration/products/{id}`).
     * Send at least one of the create fields; the others keep their values. Send
     * `description`, `unit` or `externalReference` as an empty string to clear it,
     * and `images => []` to clear the images; a list replaces the whole list. Never
     * retried.
     *
     * @param  array<string, mixed>  $params
     * @return Product
     */
    public function update(string $id, array $params): array
    {
        $fields = $this->writeFields($params);

        if ($fields === []) {
            throw new PaylinkValidationException('Send at least one of name, price, currency, description, unit, images or externalReference.', 'fields');
        }

        if (array_key_exists('price', $fields)) {
            $this->assertPrice($fields['price']);
        }

        $this->assertImages($params['images'] ?? null);

        return $this->toProduct($this->records->update($id, $fields));
    }

    /**
     * Delete a product (`DELETE /api/v2/integration/products/{id}`). Refused with a
     * 409 while a pay request or an estimate uses it. Never retried.
     *
     * @return array{deleted: bool}
     */
    public function delete(string $id): array
    {
        return ['deleted' => ($this->records->remove($id)['deleted'] ?? false) === true];
    }

    /**
     * How many products you have and how many were added in the range; with
     * `granularity` (`day`, `week` or `month`, which needs both `from` and `to`, at
     * most 366 days apart), the number added in each period
     * (`GET /api/v2/integration/products/stats`). `from` and `to` are inclusive
     * `YYYY-MM-DD` days, or date objects read as their UTC day.
     *
     * @param  array<string, mixed>  $params
     * @return array{range: Range, products: int, added: int, series?: array<int, array{periodStart: string, added: int}>}
     */
    public function stats(array $params = []): array
    {
        $data = $this->records->stats($params);
        $series = RecordWire::series($data['series'] ?? null, static fn (array $entry): array => [
            'periodStart' => (string) $entry['period_start'],
            'added' => (int) $entry['added'],
        ]);

        return [
            'range' => RecordWire::range($this->arrayOf($data['range'] ?? null)),
            'products' => (int) ($data['products'] ?? 0),
            'added' => (int) ($data['added'] ?? 0),
            ...($series === null ? [] : ['series' => $series]),
        ];
    }

    /**
     * The sales of one product over the range: pay requests, quantity sold (which
     * can have decimals), revenue per currency in minor units, and the first and
     * last sale day (`GET /api/v2/integration/products/{id}/stats`).
     *
     * @param  array<string, mixed>  $params
     * @return array{range: Range, payRequests: int, quantitySold: int|float, revenue: array<int, Money>, firstSoldAt: string|null, lastSoldAt: string|null, series?: array<int, array{periodStart: string, payRequests: int, quantitySold: int|float, revenue: array<int, Money>}>}
     */
    public function retrieveStats(string $id, array $params = []): array
    {
        $data = $this->records->statsOf($id, $params);
        $series = RecordWire::series($data['series'] ?? null, fn (array $entry): array => [
            'periodStart' => (string) $entry['period_start'],
            'payRequests' => (int) $entry['pay_requests'],
            'quantitySold' => $this->number($entry['quantity_sold'] ?? 0),
            'revenue' => RecordWire::money($entry['revenue'] ?? null),
        ]);

        return [
            'range' => RecordWire::range($this->arrayOf($data['range'] ?? null)),
            'payRequests' => (int) ($data['pay_requests'] ?? 0),
            'quantitySold' => $this->number($data['quantity_sold'] ?? 0),
            'revenue' => RecordWire::money($data['revenue'] ?? null),
            'firstSoldAt' => isset($data['first_sold_at']) ? (string) $data['first_sold_at'] : null,
            'lastSoldAt' => isset($data['last_sold_at']) ? (string) $data['last_sold_at'] : null,
            ...($series === null ? [] : ['series' => $series]),
        ];
    }

    /**
     * Your best selling products over the range, most units first
     * (`GET /api/v2/integration/products/top`). `limit` is 1 to 10, default 10.
     *
     * @param  array<string, mixed>  $params
     * @return array{range: Range, limit: int, products: array<int, array{product: Product, quantitySold: int|float, revenue: array<int, Money>}>}
     */
    public function top(array $params = []): array
    {
        $data = $this->records->top($params);
        $entries = isset($data['products']) && is_array($data['products']) ? array_filter($data['products'], 'is_array') : [];

        return [
            'range' => RecordWire::range($this->arrayOf($data['range'] ?? null)),
            'limit' => (int) ($data['limit'] ?? 0),
            'products' => array_values(array_map(fn (array $entry): array => [
                'product' => $this->toProduct($this->arrayOf($entry['product'] ?? null)),
                'quantitySold' => $this->number($entry['quantity_sold'] ?? 0),
                'revenue' => RecordWire::money($entry['revenue'] ?? null),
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
            'name' => $params['name'] ?? null,
            'price' => $params['price'] ?? null,
            'currency' => $params['currency'] ?? null,
            'description' => $params['description'] ?? null,
            'unit' => $params['unit'] ?? null,
            'images' => $params['images'] ?? null,
            'external_reference' => $params['externalReference'] ?? null,
        ];

        return array_filter($fields, static fn (mixed $value): bool => $value !== null);
    }

    private function assertPrice(mixed $price): void
    {
        if (! is_int($price) || $price < 0 || $price > self::MAX_PRICE) {
            throw new PaylinkValidationException(
                '`price` must be a whole number of hundredths of the major unit from 0 to ' . self::MAX_PRICE . '; 12345 is 123.45.',
                'price',
            );
        }
    }

    private function assertImages(mixed $images): void
    {
        if ($images === null) {
            return;
        }

        if (! is_array($images) || ! array_is_list($images)) {
            throw new PaylinkValidationException('`images` must be a list of URLs.', 'images');
        }

        if (count($images) > self::MAX_IMAGES) {
            throw new PaylinkValidationException('A product carries at most ' . self::MAX_IMAGES . ' images.', 'images');
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return Product
     */
    private function toProduct(array $raw): array
    {
        $images = isset($raw['images']) && is_array($raw['images']) ? array_map('strval', array_values($raw['images'])) : [];

        return [
            'id' => (string) ($raw['id'] ?? ''),
            'name' => (string) ($raw['name'] ?? ''),
            'description' => isset($raw['description']) ? (string) $raw['description'] : null,
            'price' => (int) ($raw['price'] ?? 0),
            'currency' => isset($raw['currency']) ? (string) $raw['currency'] : null,
            'unit' => isset($raw['unit']) ? (string) $raw['unit'] : null,
            'images' => $images,
            'externalReference' => isset($raw['external_reference']) ? (string) $raw['external_reference'] : null,
            'createdAt' => isset($raw['created_at']) ? (string) $raw['created_at'] : null,
            'updatedAt' => isset($raw['updated_at']) ? (string) $raw['updated_at'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayOf(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function number(mixed $value): int | float
    {
        return is_int($value) || is_float($value) ? $value : (float) $value;
    }
}
