<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core;

/**
 * Build a GetPayIn signature: HMAC-SHA256 over the empty-string concatenation of
 * the already-stringified, already-ordered values, base64-encoded, as
 * `base64_encode(hash_hmac('sha256', implode('', $data), $hashToken, true))`.
 *
 * Callers are responsible for supplying values in the exact wire order and
 * coercing them with {@see Coerce::toString()}.
 *
 * Version 2 ({@see buildV2()}) signs each field by name instead, so the order
 * the caller built the fields in cannot change the result.
 */
final class Signature
{
    /**
     * Compute the base64-encoded HMAC-SHA256 signature for the ordered values.
     *
     * @param  array<int, string>  $orderedValues  Wire values in signature order.
     */
    public static function build(array $orderedValues, #[\SensitiveParameter] string $hashToken): string
    {
        return base64_encode(hash_hmac('sha256', implode('', $orderedValues), $hashToken, true));
    }

    /**
     * Compute a version 2 signature: HMAC-SHA256 over
     * {@see canonicalPayload()}, base64-encoded.
     *
     * @param  array<array-key, string>  $fields  Already-stringified values by wire name.
     */
    public static function buildV2(SignatureContext $context, array $fields, #[\SensitiveParameter] string $hashToken, ?string $operation = null): string
    {
        return base64_encode(hash_hmac('sha256', self::canonicalPayload($context, $fields, $operation), $hashToken, true));
    }

    /**
     * The exact text a version 2 signature covers. The first line is the
     * context, followed by `:<operation>` when an operation is given (requests
     * name the route they are made for, for example `request:integration.v2.init`;
     * webhooks and return links name none). Every other line is `field=value`,
     * sorted by field name in plain byte order so the order the caller built the
     * fields in cannot change the result. Lines are joined with `\n`, with no
     * trailing newline.
     *
     * `$fields` holds already-stringified values: a missing value is the empty
     * string, and a field that was never sent has no entry at all.
     *
     * @param  array<array-key, string>  $fields
     */
    public static function canonicalPayload(SignatureContext $context, array $fields, ?string $operation = null): string
    {
        $header = $operation !== null && trim($operation) !== ''
            ? $context->value . ':' . $operation
            : $context->value;

        $names = array_map('strval', array_keys($fields));
        usort($names, static fn (string $a, string $b): int => strcmp($a, $b));

        $lines = [$header];

        foreach ($names as $name) {
            $lines[] = $name . '=' . self::escapeValue((string) ($fields[$name] ?? ''));
        }

        return implode("\n", $lines);
    }

    /**
     * Escape one value for the version 2 signed text: a backslash becomes `\\`,
     * a newline `\n` and a carriage return `\r`, so no value can introduce a line
     * separator of its own.
     */
    public static function escapeValue(string $value): string
    {
        return str_replace(['\\', "\n", "\r"], ['\\\\', '\\n', '\\r'], $value);
    }

    /**
     * Constant-time comparison of two signature strings. Returns false for
     * length mismatches without leaking timing.
     */
    public static function equals(string $expected, string $provided): bool
    {
        return hash_equals($expected, $provided);
    }
}
