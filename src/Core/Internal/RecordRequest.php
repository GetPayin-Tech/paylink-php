<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Core\SignatureContext;

/**
 * Builds the signed parts of a call on a version 2 only endpoint (products and
 * customers): a JSON body for POST and PATCH, a query string for GET and DELETE.
 *
 * `$signedOnly` holds values the signature covers that travel in the URL and not
 * in the body or query, such as the `product` id, and values GetPayIn signs
 * when they are absent, such as `page`. They are signed as given, untrimmed,
 * because they travel in the URL.
 */
final class RecordRequest
{
    /**
     * The body of a signed POST or PATCH: the trimmed fields (numbers stay numbers
     * so a JSON body carries `"price": 12345`, and the signature still reads them
     * as text), the public `token` and `signature_v2`.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, string>  $signedOnly
     * @return array<string, mixed>
     */
    public static function jsonBody(string $operation, array $fields, array $signedOnly, string $publicToken, #[\SensitiveParameter] string $hashToken): array
    {
        $body = self::trimFields($fields);

        return [
            ...$body,
            'token' => $publicToken,
            'signature_v2' => Signature::buildV2(
                SignatureContext::Request,
                [...SignableFields::flatten($body), ...$signedOnly],
                $hashToken,
                $operation,
            ),
        ];
    }

    /**
     * The query string of a signed GET or DELETE: the trimmed fields as text, the
     * public `token` and `signature_v2`. The HTTP layer percent-encodes the
     * values, so a `+`, `/` or `=` in the signature survives the trip.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, string>  $signedOnly
     * @return array<string, string>
     */
    public static function query(string $operation, array $fields, array $signedOnly, string $publicToken, #[\SensitiveParameter] string $hashToken): array
    {
        $sent = SignableFields::flatten(self::trimFields($fields));

        return [
            ...$sent,
            'token' => $publicToken,
            'signature_v2' => Signature::buildV2(SignatureContext::Request, [...$sent, ...$signedOnly], $hashToken, $operation),
        ];
    }

    /**
     * Trim every text value the way GetPayIn does, at any depth, and drop a
     * field that is null.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function trimFields(array $fields): array
    {
        $trimmed = [];

        foreach ($fields as $name => $value) {
            if ($value !== null) {
                $trimmed[$name] = self::trimValue($value);
            }
        }

        return $trimmed;
    }

    private static function trimValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return ServerTrim::trim($value);
        }

        if (is_array($value)) {
            return array_is_list($value)
                ? array_map(self::trimValue(...), $value)
                : self::trimFields($value);
        }

        return $value;
    }
}
