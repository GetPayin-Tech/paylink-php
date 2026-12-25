<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

use GetPayin\Paylink\Core\Coerce;

/**
 * Flatten request fields into the `name => text` lines a version 2 signature is
 * made of. Values are trimmed like GetPayIn trims them (except `return_state`)
 * and lists are expanded one line per element: `images => ['a', 'b']` signs as
 * `images.0=a` and `images.1=b`, an empty list as `images=`, and a list of
 * objects as `items.0.product_id=...`. A field that is null is left out, as a
 * field that was never sent.
 */
final class SignableFields
{
    /** The one field GetPayIn does not trim: the value you chose is the value it keeps. */
    private const UNTRIMMED_FIELDS = ['return_state'];

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     */
    public static function flatten(array $fields): array
    {
        $flat = [];

        foreach ($fields as $name => $value) {
            self::flattenValue((string) $name, $value, $flat);
        }

        return $flat;
    }

    /**
     * Trim a value the way GetPayIn does, unless the field is one it leaves alone.
     */
    public static function text(string $text, string $wireKey): string
    {
        return in_array($wireKey, self::UNTRIMMED_FIELDS, true) ? $text : ServerTrim::trim($text);
    }

    /**
     * @param  array<string, string>  $out
     */
    private static function flattenValue(string $name, mixed $value, array &$out): void
    {
        if ($value === null) {
            return;
        }

        if (is_array($value)) {
            if ($value === []) {
                $out[$name] = '';
            }

            foreach ($value as $key => $element) {
                self::flattenValue($name . '.' . $key, $element, $out);
            }

            return;
        }

        $out[$name] = self::text(Coerce::toString($value), $name);
    }
}
