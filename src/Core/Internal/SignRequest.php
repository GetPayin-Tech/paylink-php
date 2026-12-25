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

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public static function build(EndpointSpec $spec, array $input, string $publicToken, string $hashToken): array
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

        foreach ($spec->fields as $field) {
            $append($input[$field->sdk] ?? null, $field->wire, $field->signed, $field->uppercase);
        }

        if ($spec->countryStateBlock) {
            self::appendCountryStateBlock($input, $append);
        }

        return [
            ...$body,
            'token' => $publicToken,
            'signature' => Signature::build($signedValues, $hashToken),
            'signature_v2' => Signature::buildV2(SignatureContext::Request, $signedFields, $hashToken, $spec->operation),
        ];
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
