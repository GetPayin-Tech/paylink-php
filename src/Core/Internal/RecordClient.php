<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Http\RequestOptions;

/**
 * The signed calls the products and customers resources share. Both families
 * sign with version 2 only, name their routes the same way, and differ in the
 * fields they take and the records they return, which the resource decides.
 *
 * GET and DELETE carry the token and signature in the query string; POST and
 * PATCH carry them in the JSON body. A call that names one record signs its id,
 * as given, under the route parameter's name.
 */
final class RecordClient
{
    /**
     * @param  string  $collection  The path segment: `products`.
     * @param  string  $route  The route parameter, signed with the id from the URL: `product`.
     */
    public function __construct(
        private readonly Config $config,
        private readonly RequestExecutor $http,
        private readonly string $collection,
        private readonly string $route,
    ) {}

    /**
     * The whole list answer: `data` and `meta`.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function list(array $params): array
    {
        $page = $params['page'] ?? null;

        if ($page !== null && (! is_int($page) || $page < 1)) {
            throw new PaylinkValidationException('`page` must be a whole number of 1 or more.', 'page');
        }

        return $this->http->object(new RequestOptions(
            method: 'GET',
            path: $this->path(),
            query: RecordRequest::query(
                $this->operation('index'),
                ['page' => $page, 'search' => $params['search'] ?? null, 'external_reference' => $params['externalReference'] ?? null],
                $page === null ? ['page' => '1'] : [],
                $this->config->publicToken,
                $this->config->hashToken(),
            ),
            envelope: true,
        ));
    }

    /**
     * Create a record. Every create carries an `Idempotency-Key`: the caller's,
     * or one made here when the caller gave none or a blank one. The key is
     * chosen once per call and sent unchanged on every retry, so a create that
     * timed out and is repeated returns the first record instead of making a
     * second. It also makes the call safe for the SDK to retry.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function create(array $fields, ?string $idempotencyKey): array
    {
        return $this->http->object(new RequestOptions(
            method: 'POST',
            path: $this->path(),
            body: RecordRequest::jsonBody($this->operation('store'), $fields, [], $this->config->publicToken, $this->config->hashToken()),
            idempotencyKey: $idempotencyKey !== null && trim($idempotencyKey) !== '' ? $idempotencyKey : self::newKey(),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieve(string $id): array
    {
        return $this->http->object(new RequestOptions(
            method: 'GET',
            path: $this->path($id),
            query: $this->query('show', [], $id),
        ));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function update(string $id, array $fields): array
    {
        return $this->http->object(new RequestOptions(
            method: 'PATCH',
            path: $this->path($id),
            body: RecordRequest::jsonBody($this->operation('update'), $fields, [$this->route => $id], $this->config->publicToken, $this->config->hashToken()),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function remove(string $id): array
    {
        return $this->http->object(new RequestOptions(
            method: 'DELETE',
            path: $this->path($id),
            query: $this->query('destroy', [], $id),
        ));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function stats(array $params): array
    {
        return $this->http->object(new RequestOptions(
            method: 'GET',
            path: $this->path('stats'),
            query: $this->query('stats', $this->statsFields($params)),
        ));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function statsOf(string $id, array $params): array
    {
        return $this->http->object(new RequestOptions(
            method: 'GET',
            path: $this->path($id) . '/stats',
            query: $this->query($this->route . '-stats', $this->statsFields($params), $id),
        ));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function top(array $params): array
    {
        $limit = $params['limit'] ?? null;

        if ($limit !== null && (! is_int($limit) || $limit < 1 || $limit > 10)) {
            throw new PaylinkValidationException('`limit` must be a whole number from 1 to 10.', 'limit');
        }

        return $this->http->object(new RequestOptions(
            method: 'GET',
            path: $this->path('top'),
            query: $this->query('top', [
                'from' => $this->formatDay($params['from'] ?? null, 'from'),
                'to' => $this->formatDay($params['to'] ?? null, 'to'),
                'limit' => $limit,
            ]),
        ));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     */
    private function query(string $action, array $fields, ?string $id = null): array
    {
        return RecordRequest::query(
            $this->operation($action),
            $fields,
            $id === null ? [] : [$this->route => $id],
            $this->config->publicToken,
            $this->config->hashToken(),
        );
    }

    private function operation(string $action): string
    {
        return 'integration.v2.' . $this->collection . '.' . $action;
    }

    /**
     * The path of the collection, or of one record when an id is given. A blank
     * id is refused here: an empty path segment would address the collection, so a
     * delete with no id would be a request to delete the list.
     *
     * @throws PaylinkValidationException
     */
    private function path(?string $id = null): string
    {
        $base = '/api/v2/integration/' . $this->collection;

        if ($id === null) {
            return $base;
        }

        if (trim($id) === '') {
            throw new PaylinkValidationException("The {$this->route} id is required and must be a non-empty string.", 'id');
        }

        return $base . '/' . rawurlencode($id);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function statsFields(array $params): array
    {
        return [
            'from' => $this->formatDay($params['from'] ?? null, 'from'),
            'to' => $this->formatDay($params['to'] ?? null, 'to'),
            'granularity' => $params['granularity'] ?? null,
        ];
    }

    /**
     * A day as `YYYY-MM-DD`. A string is passed on as given (GetPayIn checks the
     * format); a date object is read as its UTC calendar day.
     *
     * @throws PaylinkValidationException
     */
    private function formatDay(mixed $value, string $field): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        }

        throw new PaylinkValidationException("`{$field}` must be a date string or a date object.", $field);
    }

    /** A random version 4 UUID, used as the idempotency key of a create the caller gave none for. */
    private static function newKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
