<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

/**
 * Maps the shared parts of a products or customers answer from the wire's
 * snake_case to the SDK's camelCase.
 */
final class RecordWire
{
    /**
     * @param  array<string, mixed>  $raw
     * @return array{from: string|null, to: string|null, timezone: string}
     */
    public static function range(array $raw): array
    {
        return [
            'from' => isset($raw['from']) ? (string) $raw['from'] : null,
            'to' => isset($raw['to']) ? (string) $raw['to'] : null,
            'timezone' => (string) ($raw['timezone'] ?? ''),
        ];
    }

    /**
     * Money per currency, in minor units.
     *
     * @return array<int, array{currency: string, amount: int}>
     */
    public static function money(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_map(
            static fn (array $entry): array => ['currency' => (string) $entry['currency'], 'amount' => (int) $entry['amount']],
            array_filter($raw, 'is_array'),
        ));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{currentPage: int, lastPage: int, perPage: int, total: int}
     */
    public static function meta(array $raw): array
    {
        return [
            'currentPage' => (int) ($raw['current_page'] ?? 1),
            'lastPage' => (int) ($raw['last_page'] ?? 1),
            'perPage' => (int) ($raw['per_page'] ?? 0),
            'total' => (int) ($raw['total'] ?? 0),
        ];
    }

    /**
     * A list answer with its records mapped one by one.
     *
     * @template T
     *
     * @param  array<string, mixed>  $answer
     * @param  callable(array<string, mixed>): T  $map
     * @return array{data: array<int, T>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public static function page(array $answer, callable $map): array
    {
        $records = isset($answer['data']) && is_array($answer['data']) ? $answer['data'] : [];
        $meta = isset($answer['meta']) && is_array($answer['meta']) ? $answer['meta'] : [];

        return [
            'data' => array_values(array_map($map, array_filter($records, 'is_array'))),
            'meta' => self::meta($meta),
        ];
    }

    /**
     * Map an optional series, leaving it out (null) when the answer has none.
     *
     * @template T
     *
     * @param  callable(array<string, mixed>): T  $map
     * @return array<int, T>|null
     */
    public static function series(mixed $raw, callable $map): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        return array_values(array_map($map, array_filter($raw, 'is_array')));
    }
}
