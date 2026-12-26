<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

/**
 * Reads the figures of a completed charge answer. `invoice_id` and `amount` are
 * whole numbers: an integer, a float with no fraction, or a string of digits
 * (with an optional sign). Anything else, such as `"abc"`, would read as 0, and
 * an SDK that reports an amount of 0 for a charge that may have gone through
 * hides the outcome, so the answer is refused instead.
 */
final class ChargeFigures
{
    /** The `data` fields that must be whole numbers. */
    private const WHOLE = ['invoice_id', 'amount'];

    /** Whether the value is an integer or reads as one exactly. */
    public static function isWhole(mixed $value): bool
    {
        return match (true) {
            is_int($value) => true,
            is_float($value) => is_finite($value) && floor($value) === $value && abs($value) < 1.0E+18,
            is_string($value) => preg_match('/^[+-]?\d{1,18}$/', $value) === 1,
            default => false,
        };
    }

    /**
     * The named fields of `$data` the SDK cannot read: absent, not a scalar, or
     * (for `invoice_id` and `amount`) not a whole number.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return list<string>
     */
    public static function unreadable(array $data, array $fields): array
    {
        return array_values(array_filter($fields, function (string $field) use ($data): bool {
            $value = $data[$field] ?? null;

            return ! is_scalar($value) || (in_array($field, self::WHOLE, true) && ! self::isWhole($value));
        }));
    }
}
