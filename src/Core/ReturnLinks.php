<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core;

use GetPayin\Paylink\Core\Concerns\LogsAction;
use GetPayin\Paylink\Core\Exceptions\PaylinkSignatureException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Internal\CoreFields;
use GetPayin\Paylink\Core\ReturnLink\VerifiedReturnLink;
use Psr\Log\LoggerInterface;

/**
 * Verifies the address a payer is sent back to after paying: the browser
 * redirect to your `redirectionUrl`, and the return link of a mobile app
 * integration.
 *
 * Both carry `success`, `invoice_id`, `invoice_status`, `message` and, when you
 * created the payment with an `externalReference`, `external_reference`, all
 * signed. They also carry `signature` (version 1) and `signature_v2`. `state`
 * (your `returnState`) is added after the signatures and is not covered by
 * them. Other fields on the link are not verified.
 *
 * A payer controls their own browser, so never mark an order paid from a return
 * link alone when a webhook can confirm it: verify the link to show the right
 * page, and let the webhook be the record.
 *
 * The `redirectionUrl` you register must not contain a `#fragment`: the result
 * parameters are added to it as a query string, and a fragment is never sent to
 * your server. A string link that contains a `#` is refused.
 */
final class ReturnLinks
{
    use LogsAction;

    /** Parameters the signatures cover, in version 1 order. Anything else on the link is yours or unsigned. */
    private const SIGNED_PARAMETERS = ['success', 'invoice_id', 'invoice_status', 'message', 'external_reference'];

    /** Parameters that must not be repeated: a repeat could be read either way. */
    private const SINGLE_VALUE_PARAMETERS = [
        'success', 'invoice_id', 'invoice_status', 'message', 'external_reference',
        'signature', 'signature_v2', 'state', 'auth_code', 'card_token',
    ];

    /** The option names {@see verify()} accepts. */
    private const OPTIONS = ['context', 'hashToken', 'expectedState', 'requireSignatureV2'];

    public function __construct(private readonly Config $config) {}

    /**
     * Verify a return link and return its fields. Throws
     * {@see PaylinkSignatureException} when a signature is missing or does not
     * match, or when `expectedState` is given and the link's `state` differs.
     *
     * `$link` is the query parameters as an array, or a string: the full address
     * (a web page's `https://...` or an app's `myapp://...` deep link) or just its
     * query string.
     *
     * On a server, pass the array your framework parsed (`$request->query()` in
     * Laravel, `$_GET` in plain PHP): that is what your code reads, so it is what
     * must be verified. `fullUrl()`, `getQueryString()` and `getRequestUri()` can
     * differ from what PHP parsed, so they are not the input for a server-side
     * check. A string is for a link your app received itself, such as an app deep
     * link posted to your server.
     *
     * Act only on the values of the returned {@see VerifiedReturnLink}, never on
     * the request's own parameters: only the returned values were verified.
     *
     * A parameter the verifier reads must be a string or a number: a framework
     * may parse a repeated or bracketed name into an array, so such a parameter
     * is refused. A signed parameter
     * that is `null` is read as an empty string, which is how GetPayIn signs an
     * empty value and what `ConvertEmptyStringsToNull` leaves of `message=`. The
     * values GetPayIn puts on a link have no white space at either end, so
     * `TrimStrings` leaves them as they are.
     *
     * Options:
     * - `context` (required): `redirect` for the address the payer's browser
     *   returns to, `app_return` for a mobile app's return link. A version 2
     *   signature names the link it was made for, so a signature from one never
     *   verifies as the other. A {@see SignatureContext} case works too.
     * - `hashToken`: overrides the client's hash token.
     * - `expectedState`: the `returnState` you sent when you created the payment.
     *   When the key is present, the link's `state` must equal it, and a null or
     *   empty value is refused, because it usually means the state you stored was
     *   lost and skipping the check would accept any `state`. Leave the key out to
     *   skip the check.
     * - `requireSignatureV2` (default true): a link that carries no
     *   `signature_v2` is refused unless this is false, which falls back to the
     *   version 1 signature. Version 2 binds each value to its field, so the SDK
     *   trusts more fields under it: leave this on unless your integration does
     *   not send version 2.
     *
     * When the link carries `signature_v2` it must verify, and a mismatch is
     * never retried against version 1. A version 1 result leaves `message` and
     * `externalReference` null, see {@see VerifiedReturnLink}.
     *
     * @param  array<string, mixed>|string  $link
     * @param  array<string, mixed>  $options
     *
     * @throws PaylinkSignatureException
     * @throws PaylinkValidationException When an option is unknown or `context` is missing or invalid.
     */
    public function verify(array | string $link, #[\SensitiveParameter] array $options): VerifiedReturnLink
    {
        $context = $this->contextFrom($options);
        $hashToken = $this->hashTokenFrom($options);
        $requireV2 = ($options['requireSignatureV2'] ?? true) !== false;
        $params = $this->parameters($link);
        $providedV2 = $params['signature_v2'] ?? null;

        if ($providedV2 !== null) {
            $this->assertCoreFieldsPresent($params);

            if (! Signature::equals(Signature::buildV2($context, $this->signedFields($params), $hashToken), $providedV2)) {
                $this->refuse('Return link signature verification failed.');
            }

            $this->assertExpectedState($params, $options);

            return $this->toLink($params, 2);
        }

        if ($requireV2) {
            $this->refuse('Return link is missing signature_v2.');
        }

        $provided = $params['signature'] ?? '';

        if ($provided === '') {
            $this->refuse('Return link is missing a signature.');
        }

        if (! CoreFields::hasValidShape($params['success'] ?? null, $params['invoice_id'] ?? null, $params['invoice_status'] ?? null, $params['message'] ?? null)) {
            $this->refuse('Return link does not have the expected shape.');
        }

        if (! Signature::equals($this->signatureV1($params, $hashToken), $provided)) {
            $this->refuse('Return link signature verification failed.');
        }

        $this->assertExpectedState($params, $options);

        return $this->toLink($params, 1);
    }

    /**
     * Non-throwing variant of {@see verify()}, with the same input rules: pass
     * `$request->query()` on a server. It returns no values, so call {@see verify()}
     * and act on what it returns. A misuse of the options still
     * throws {@see PaylinkValidationException}: that is a bug in the caller, not
     * a bad link.
     *
     * @param  array<string, mixed>|string  $link
     * @param  array<string, mixed>  $options
     */
    public function isValid(array | string $link, #[\SensitiveParameter] array $options): bool
    {
        try {
            $this->verify($link, $options);

            return true;
        } catch (PaylinkSignatureException) {
            return false;
        }
    }

    protected function logger(): LoggerInterface
    {
        return $this->config->logger;
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @throws PaylinkValidationException
     */
    private function hashTokenFrom(#[\SensitiveParameter] array $options): string
    {
        if (! array_key_exists('hashToken', $options)) {
            return $this->config->hashToken();
        }

        if (! is_string($options['hashToken']) || $options['hashToken'] === '') {
            throw new PaylinkValidationException('`hashToken` must be a non-empty string.', 'hashToken');
        }

        return $options['hashToken'];
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @throws PaylinkValidationException
     */
    private function contextFrom(#[\SensitiveParameter] array $options): SignatureContext
    {
        foreach (array_keys($options) as $name) {
            if (! in_array($name, self::OPTIONS, true)) {
                throw new PaylinkValidationException("Unknown return link option \"{$name}\".", (string) $name);
            }
        }

        $context = $options['context'] ?? null;
        $context = $context instanceof SignatureContext ? $context : (is_string($context) ? SignatureContext::tryFrom($context) : null);

        if ($context !== SignatureContext::Redirect && $context !== SignatureContext::AppReturn) {
            throw new PaylinkValidationException("`context` must be 'redirect' or 'app_return'.", 'context');
        }

        return $context;
    }

    /**
     * The signed fields exactly as GetPayIn signs them: the four core fields
     * (a `message` the link does not carry was signed as empty, because an empty
     * message is dropped from the query string) and `external_reference` only
     * when the link has one.
     *
     * @param  array<string, string>  $params
     * @return array<string, string>
     */
    private function signedFields(array $params): array
    {
        $fields = [];

        foreach (self::SIGNED_PARAMETERS as $name) {
            if (isset($params[$name])) {
                $fields[$name] = $params[$name];
            }
        }

        $fields['message'] ??= '';

        return $fields;
    }

    /**
     * Refuse a version 2 link that lacks a field the verified result reports: the
     * server always signs `success`, `invoice_id` and `invoice_status`. Only
     * `message` may be missing, because an empty one is dropped from the query.
     *
     * @param  array<string, string>  $params
     */
    private function assertCoreFieldsPresent(array $params): void
    {
        foreach (['success', 'invoice_id', 'invoice_status'] as $name) {
            if (! isset($params[$name])) {
                $this->refuse("Return link is missing \"{$name}\".");
            }
        }
    }

    /**
     * @param  array<string, string>  $params
     */
    private function signatureV1(array $params, #[\SensitiveParameter] string $hashToken): string
    {
        $fields = $this->signedFields($params);
        $values = [];

        foreach (self::SIGNED_PARAMETERS as $name) {
            if (isset($fields[$name])) {
                $values[] = $fields[$name];
            }
        }

        return Signature::build($values, $hashToken);
    }

    /**
     * Compare the link's `state` with the one you sent, in constant time. A link
     * with no `state` fails when one was expected. An `expectedState` key whose
     * value is null or empty is refused rather than skipped.
     *
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $options
     */
    private function assertExpectedState(array $params, #[\SensitiveParameter] array $options): void
    {
        if (! array_key_exists('expectedState', $options)) {
            return;
        }

        $expected = $options['expectedState'];

        if (! is_string($expected) || $expected === '') {
            $this->refuse('Return link expectedState is empty.');
        }

        $actual = $params['state'] ?? null;

        if ($actual === null || ! Signature::equals($actual, $expected)) {
            $this->refuse('Return link state does not match the expected state.');
        }
    }

    /**
     * @param  array<string, string>  $params
     */
    private function toLink(array $params, int $signatureVersion): VerifiedReturnLink
    {
        return new VerifiedReturnLink(
            signatureVersion: $signatureVersion,
            success: ($params['success'] ?? '') === '1',
            invoiceId: (int) ($params['invoice_id'] ?? 0),
            invoiceStatus: $params['invoice_status'] ?? '',
            raw: $params,
            message: $signatureVersion === 2 ? ($params['message'] ?? '') : null,
            unverifiedMessage: $signatureVersion === 1 ? ($params['message'] ?? '') : null,
            externalReference: $signatureVersion === 2 ? ($params['external_reference'] ?? null) : null,
            state: $params['state'] ?? null,
            unverifiedAuthCode: $params['auth_code'] ?? null,
            unverifiedCardToken: $params['card_token'] ?? null,
        );
    }

    /**
     * The link's query parameters as one value each. A parameter the signatures
     * or the `state` depend on that appears twice is refused. For a
     * string link, PHP's own reading of the query must agree on every parameter the
     * verifier reads, see {@see assertPhpReadsTheSame()}.
     *
     * @param  array<string, mixed>|string  $link
     * @return array<string, string>
     */
    private function parameters(array | string $link): array
    {
        $params = [];

        foreach ($this->pairs($link) as [$name, $value]) {
            if (in_array($name, self::SINGLE_VALUE_PARAMETERS, true) && array_key_exists($name, $params)) {
                $this->refuse("Return link repeats the \"{$name}\" parameter.");
            }

            $params[$name] = $value;
        }

        if (is_string($link)) {
            $this->assertPhpReadsEachPairTheSame($this->segments($link));
            $this->assertPhpReadsTheSame($this->queryOf($link), $params);
            $this->assertPhpReadsTheWholeLinkTheSame($link, $params);
        }

        return $params;
    }

    /**
     * The name and value pairs of a link. For an array, a parameter the verifier
     * reads must be a string or a number: a framework that parses a repeated or
     * bracketed name into an array would otherwise have it joined into a value no
     * one sent, so it is refused. Other array entries that are not scalars are
     * ignored.
     *
     * @param  array<string, mixed>|string  $link
     * @return array<int, array{0: string, 1: string}>
     */
    private function pairs(array | string $link): array
    {
        if (is_string($link)) {
            return $this->pairsFromString($link);
        }

        $pairs = [];

        foreach ($link as $name => $value) {
            $name = (string) $name;

            if ($value === null) {
                if (in_array($name, self::SIGNED_PARAMETERS, true)) {
                    $pairs[] = [$name, ''];
                }

                continue;
            }

            $single = in_array($name, self::SINGLE_VALUE_PARAMETERS, true);

            if (is_string($value) || is_int($value) || is_float($value)) {
                $pairs[] = [$name, (string) $value];

                continue;
            }

            if ($single) {
                $this->refuse("Return link parameter \"{$name}\" is not a single value.");
            }
        }

        return $pairs;
    }

    /**
     * Read a string link: decode the `name=value` pairs of its query the way a
     * browser reads a query string, splitting on every `arg_separator.input`
     * character. The values are not read with `parse_str`: it rewrites dots and
     * brackets in names, and could turn a repeated name into an array. What PHP
     * makes of the same query is checked separately, see
     * {@see assertPhpReadsTheSame()}.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function pairsFromString(string $link): array
    {
        $pairs = [];

        foreach ($this->segments($link) as $segment) {
            [$name, $value] = array_pad(explode('=', $segment, 2), 2, '');
            $pairs[] = [urldecode($name), urldecode($value)];
        }

        return $pairs;
    }

    /**
     * The raw, non-empty `name=value` segments of a string link's query, split on
     * every `arg_separator.input` character.
     *
     * @return array<int, string>
     */
    private function segments(string $link): array
    {
        $parts = preg_split('/[' . preg_quote($this->argSeparators(), '/') . ']/', $this->queryOf($link)) ?: [];

        return array_values(array_filter($parts, static fn (string $segment): bool => $segment !== ''));
    }

    /**
     * The query string of a link: what follows the first `?`, or the whole string
     * when it has none.
     *
     * A link is refused when it holds a `#`. GetPayIn percent-encodes every
     * value it puts on a link, so a raw `#` is never part of a genuine query: it
     * could only start a fragment, which the `redirectionUrl` must not carry. A link is also
     * refused when the text before its first `?` is not an address, which is
     * what starts with `scheme://` or with `/`: PHP reads text that holds `=` or
     * an `arg_separator.input` character as parameters, and it is not part of the
     * query this class would verify. An address may hold `=` or a separator in
     * its path (`https://shop.example/p=1?...`), because it is not read as
     * parameters. A `?` with nothing before it (the form of `location.search`) is
     * accepted. A second `?` in the query is refused too, because GetPayIn
     * percent-encodes every value, so a raw one is never genuine.
     *
     * @throws PaylinkSignatureException
     */
    private function queryOf(string $link): string
    {
        if (str_contains($link, '#')) {
            $this->refuse('Return link contains a "#".');
        }

        $mark = strpos($link, '?');

        if ($mark === false) {
            return $link;
        }

        if ($mark > 0 && preg_match('#^(?:[A-Za-z][A-Za-z0-9+.\-]*://|/)#', $link) !== 1) {
            $this->refuseTextBeforeQueryMark(substr($link, 0, $mark));
        }

        $query = substr($link, $mark + 1);

        if (str_contains($query, '?')) {
            $this->refuse('Return link has a "?" inside its query.');
        }

        return $query;
    }

    /**
     * Refuse the text before the first `?` of a link when it is not an address,
     * naming whether PHP would read it as parameters or it is simply not an
     * address.
     *
     * @throws PaylinkSignatureException
     */
    private function refuseTextBeforeQueryMark(string $text): never
    {
        if (preg_match('/[=' . preg_quote($this->argSeparators(), '/') . ']/', $text) === 1) {
            $this->refuse('Return link has parameters before its "?".');
        }

        $this->refuse('Return link has text before its "?" that is not an address.');
    }

    /**
     * Refuse a link whose query PHP reads differently from this class. PHP
     * rewrites names (dots, spaces, an unmatched `[`, a NUL), nests bracketed
     * ones, deletes what a too-deep name overwrites and stops at
     * `max_input_vars`, and a framework hands the application that result, not
     * the query as sent. So PHP's own parser, `parse_str`, reads the whole query
     * once, with the same `arg_separator.input` and limits as for `$_GET`, and
     * every parameter the verifier reads or signs must come out the same: the
     * same string when this class has a value, and no entry at all when it has
     * none. Any difference means what was verified is not what the application
     * would read. The parser's warnings are silenced with `@`, so a handler that
     * honors `error_reporting()` never turns them into an exception.
     *
     * @param  array<string, string>  $params
     *
     * @throws PaylinkSignatureException
     */
    private function assertPhpReadsTheSame(string $query, array $params): void
    {
        @parse_str($query, $registered);

        foreach (self::SINGLE_VALUE_PARAMETERS as $name) {
            $same = array_key_exists($name, $params)
                ? ($registered[$name] ?? null) === $params[$name]
                : ! array_key_exists($name, $registered);

            if (! $same) {
                $this->refuse("Return link is read differently by PHP for the \"{$name}\" parameter.");
            }
        }
    }

    /**
     * Refuse an address whose text before the first `?` holds `=` or an
     * `arg_separator.input` character when PHP reads a parameter out of it that
     * the query does not give. The address is not part of the query this class
     * verifies, but PHP's `$_GET` is built from the whole string, so the whole
     * string is read once with `parse_str`: every parameter the verifier reads
     * that comes out present must match this class's value, and must not be
     * present when this class has none. A parameter PHP does not read at all
     * stays allowed, so a genuine address such as `https://shop.example/p=1?...`
     * still verifies.
     *
     * @param  array<string, string>  $params
     *
     * @throws PaylinkSignatureException
     */
    private function assertPhpReadsTheWholeLinkTheSame(string $link, array $params): void
    {
        $mark = strpos($link, '?');

        if ($mark === false || $mark === 0) {
            return;
        }

        $before = substr($link, 0, $mark);

        if (preg_match('/[=' . preg_quote($this->argSeparators(), '/') . ']/', $before) !== 1) {
            return;
        }

        @parse_str($link, $registered);

        foreach (self::SINGLE_VALUE_PARAMETERS as $name) {
            if (! array_key_exists($name, $registered)) {
                continue;
            }

            if (! array_key_exists($name, $params) || $registered[$name] !== $params[$name]) {
                $this->refuse("Return link is read differently by PHP for the \"{$name}\" parameter.");
            }
        }
    }

    /**
     * Refuse a link when any single pair is read differently by PHP, whatever the
     * order of the pairs. A framework may hand over the query with its pairs
     * sorted, so a check that depends on which pair comes last would judge a
     * different query than the one PHP registered. Each pair is therefore judged
     * alone, with PHP's own parser as the oracle:
     *
     * 1. More pairs than `max_input_vars` are refused: PHP drops the rest in an
     *    order this class cannot know, so a dropped read parameter cannot be ruled out.
     * 2. A pair that PHP registers under a read parameter's name must spell that
     *    name exactly. This rules out a renamed name (a dot, a space, a `+`), a
     *    name cut at a NUL and an unmatched or misordered bracket.
     * 3. A pair placed after a read parameter must leave that parameter in place
     *    as the same scalar. This rules out a pair that PHP's nesting limit or a
     *    nested name uses to delete or replace it.
     *
     * Warnings from the parser are silenced with `@`, so a handler that honors
     * `error_reporting()` never turns them into an exception.
     *
     * @param  array<int, string>  $segments
     *
     * @throws PaylinkSignatureException
     */
    private function assertPhpReadsEachPairTheSame(array $segments): void
    {
        $maxInputVars = (int) ini_get('max_input_vars');

        if ($maxInputVars > 0 && count($segments) > $maxInputVars) {
            $this->refuse('Return link has more parameters than PHP reads.');
        }

        $separator = str_contains($this->argSeparators(), '&') ? '&' : $this->argSeparators()[0];

        foreach ($segments as $segment) {
            $rawName = urldecode(explode('=', $segment, 2)[0]);

            @parse_str($segment, $alone);

            foreach (array_keys($alone) as $key) {
                if (in_array((string) $key, self::SINGLE_VALUE_PARAMETERS, true) && $rawName !== (string) $key) {
                    $this->refuse("Return link is read differently by PHP for the \"{$key}\" parameter.");
                }
            }

            foreach (self::SINGLE_VALUE_PARAMETERS as $name) {
                if ($rawName === $name) {
                    continue;
                }

                @parse_str(rawurlencode($name) . '=x' . $separator . $segment, $together);

                if (($together[$name] ?? null) !== 'x') {
                    $this->refuse("Return link is read differently by PHP for the \"{$name}\" parameter.");
                }
            }
        }
    }

    /**
     * Every character PHP splits a query string on: `arg_separator.input`, which
     * is `&` unless your PHP configuration sets more, such as `&;`.
     */
    private function argSeparators(): string
    {
        $separators = (string) ini_get('arg_separator.input');

        return $separators === '' ? '&' : $separators;
    }

    /**
     * @throws PaylinkSignatureException
     */
    private function refuse(string $message): never
    {
        $this->logWarning('Return link rejected: ' . $message);

        throw new PaylinkSignatureException($message);
    }
}
