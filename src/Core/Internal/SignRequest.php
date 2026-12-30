<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

use GetPayin\Paylink\Core\Coerce;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Core\SignatureContext;

/**
 * Turn a camelCase SDK request array into the signed wire body for an
 * {@see EndpointSpec}. The returned array is ready to POST as JSON: it contains
 * the endpoint's fields (snake_case), the public `token`, and both signatures:
 * `signature` (version 1) and `signature_v2` (version 2, bound to the
 * endpoint's operation name).
 *
 * Both signatures are built from the same coerced, trimmed strings that go into
 * the body, skipping fields the caller did not provide, as GetPayIn does when it
 * checks the signature. Version 1
 * concatenates them in the spec's order; version 2 names each one and sorts
 * them. Sending both lets one SDK call work against an integration that still
 * accepts version 1 and one that requires version 2.
 *
 * Every text value is trimmed the way GetPayIn trims it before it verifies
 * (see {@see ServerTrim}), except `return_state`, and a value that is empty after
 * trimming is sent and signed as empty.
 */
final class SignRequest
{
    private const MAX_ITEMS = 50;

    private const MAX_ITEM_QUANTITY = 10_000;

    private const MAX_PRODUCT_ID_LENGTH = 64;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string|array<int, array{product_id: string, quantity: int}>>
     */
    public static function build(EndpointSpec $spec, array $input, string $publicToken, #[\SensitiveParameter] string $hashToken): array
    {
        $signedValues = [];
        $signedFields = [];
        $body = [];

        $append = static function (mixed $value, string $wireKey, bool $signed, bool $uppercase = false) use (&$signedValues, &$signedFields, &$body): void {
            if ($value === null) {
                return;
            }

            $stringValue = self::normalizeText(Coerce::toString($value), $wireKey, $uppercase);
            $body[$wireKey] = $stringValue;

            if ($signed) {
                $signedValues[] = $stringValue;
                $signedFields[$wireKey] = $stringValue;
            }
        };

        if ($spec->countryStateBlock) {
            $input = self::withNormalizedCountry($input);
            self::assertCountryStateBlock($input);
        }

        $appendBlock = static function () use ($spec, $input, $append): void {
            if ($spec->countryStateBlock) {
                self::appendCountryStateBlock($input, $append);
            }
        };

        foreach ($spec->fields as $field) {
            $value = $input[$field->sdk] ?? null;

            if ($field->items) {
                self::appendItems($value, $field->wire, $body, $signedValues, $signedFields);
            } elseif (! ($field->skipBlank && self::isBlank($value))) {
                $append($value, $field->wire, $field->signed, $field->uppercase);
            }

            if ($field->wire === $spec->countryStateAfter) {
                $appendBlock();
            }
        }

        if ($spec->countryStateAfter === null) {
            $appendBlock();
        }

        return [
            ...$body,
            'token' => $publicToken,
            'signature' => Signature::build($signedValues, $hashToken),
            'signature_v2' => Signature::buildV2(SignatureContext::Request, $signedFields, $hashToken, $spec->operation),
        ];
    }

    /** A value GetPayIn reads as not sent: nothing, or text that is empty once trimmed. */
    private static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && ServerTrim::trim($value) === '');
    }

    /**
     * Add the `items` list: checked against GetPayIn's rules (1 to 50 entries,
     * each a saved product's id and a whole quantity from 1 to 10000), sent as a
     * list of `{product_id, quantity}`, and signed one `product_id` and one
     * `quantity` per entry in list order, which is how GetPayIn flattens it. A
     * null or missing list is not sent. An empty list is refused here as it is by
     * GetPayIn.
     *
     * @param  array<string, mixed>  $body
     * @param  array<int, string>  $signedValues
     * @param  array<string, string>  $signedFields
     */
    private static function appendItems(mixed $value, string $wireKey, array &$body, array &$signedValues, array &$signedFields): void
    {
        if ($value === null) {
            return;
        }

        $entries = self::assertItems($value);

        $body[$wireKey] = $entries;

        foreach ($entries as $position => $entry) {
            $quantity = (string) $entry['quantity'];

            $signedValues[] = $entry['product_id'];
            $signedValues[] = $quantity;
            $signedFields["{$wireKey}.{$position}.product_id"] = $entry['product_id'];
            $signedFields["{$wireKey}.{$position}.quantity"] = $quantity;
        }
    }

    /**
     * @return array<int, array{product_id: string, quantity: int}>
     *
     * @throws PaylinkValidationException
     */
    private static function assertItems(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < 1 || count($value) > self::MAX_ITEMS) {
            throw new PaylinkValidationException('`items` must be a list of 1 to ' . self::MAX_ITEMS . ' entries.', 'items');
        }

        $entries = [];

        foreach ($value as $position => $entry) {
            $productId = is_array($entry) && is_string($entry['productId'] ?? null) ? ServerTrim::trim($entry['productId']) : '';
            $quantity = is_array($entry) ? ($entry['quantity'] ?? null) : null;

            if ($productId === '' || self::length($productId) > self::MAX_PRODUCT_ID_LENGTH) {
                throw new PaylinkValidationException(
                    "items[{$position}].productId must be the id of a saved product, at most " . self::MAX_PRODUCT_ID_LENGTH . ' characters.',
                    'items',
                );
            }

            if (! is_int($quantity) || $quantity < 1 || $quantity > self::MAX_ITEM_QUANTITY) {
                throw new PaylinkValidationException(
                    "items[{$position}].quantity must be a whole number from 1 to " . self::MAX_ITEM_QUANTITY . '.',
                    'items',
                );
            }

            $entries[] = ['product_id' => $productId, 'quantity' => $quantity];
        }

        return $entries;
    }

    /** The length of a text in characters, not bytes. */
    private static function length(string $text): int
    {
        return count(preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * The text GetPayIn will read for one value: trimmed (except
     * `return_state`) and, for a field GetPayIn upper-cases before it verifies,
     * upper-cased the way PHP does.
     */
    private static function normalizeText(string $text, string $wireKey, bool $uppercase): string
    {
        $trimmed = SignableFields::text($text, $wireKey);

        return $uppercase ? ServerTrim::asciiUpperCase($trimmed) : $trimmed;
    }

    /**
     * Upper-case the billing country so the United States and Canada are
     * recognized however the caller spelled them.
     *
     * The country is matched exactly here and again on GetPayIn, so `us` used
     * to satisfy neither: the state and postal code were quietly left out of the
     * request, and the charge reached the gateway with no address for the issuer
     * to verify. The two spellings now mean the same country, and the upper-cased
     * value is the one signed and sent, so GetPayIn rebuilds the same signature.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function withNormalizedCountry(array $input): array
    {
        $country = $input['country'] ?? null;

        if (! is_string($country)) {
            return $input;
        }

        return [...$input, 'country' => ServerTrim::asciiUpperCase(ServerTrim::trim($country))];
    }

    /**
     * Refuse a United States or Canadian billing address that is missing the
     * state or postal code the gateway checks against the card, naming the field
     * that is absent. Failing here turns a 422 about a field the caller did not
     * know was conditional into a message that names it.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws PaylinkValidationException
     */
    private static function assertCountryStateBlock(array $input): void
    {
        $country = $input['country'] ?? null;

        if ($country === 'US') {
            self::requirePresent($input['usState'] ?? null, 'usState', 'United States');
            self::requirePresent($input['postalCode'] ?? null, 'postalCode', 'United States');

            return;
        }

        if ($country === 'CA') {
            self::requirePresent($input['canadaState'] ?? null, 'canadaState', 'Canadian');
            self::requirePresent($input['postalCode'] ?? null, 'postalCode', 'Canadian');
        }
    }

    private static function requirePresent(mixed $value, string $field, string $country): void
    {
        if (is_string($value) || is_int($value) || is_float($value)) {
            if (ServerTrim::trim((string) $value) !== '') {
                return;
            }
        }

        throw new PaylinkValidationException(
            "A {$country} billing address requires `{$field}`; the card issuer checks it against the card.",
            $field,
        );
    }

    /**
     * Append the per-country state fields (US: us_state, postal_code; CA:
     * canada_state, postal_code) after the endpoint's listed fields.
     *
     * @param  array<string, mixed>  $input
     */
    private static function appendCountryStateBlock(array $input, callable $append): void
    {
        $country = $input['country'] ?? null;

        if ($country === 'US') {
            $append($input['usState'] ?? null, 'us_state', true);
            $append($input['postalCode'] ?? null, 'postal_code', true);

            return;
        }

        if ($country === 'CA') {
            $append($input['canadaState'] ?? null, 'canada_state', true);
            $append($input['postalCode'] ?? null, 'postal_code', true);
        }
    }
}
