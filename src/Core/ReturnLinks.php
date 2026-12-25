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
 * your server. A fragment on a link you pass to {@see verify()} is ignored.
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
     * `$link` is the full address (a web page's `https://...` or an app's
     * `myapp://...` deep link), just its query string, or the query parameters as
     * an array. A parameter the verifier reads must be a string or a number: a
     * framework may parse a repeated or bracketed name into an array, and that
     * must never be joined into a value that could match `expectedState`.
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
    public function verify(array | string $link, array $options): VerifiedReturnLink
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
     * Non-throwing variant of {@see verify()}. A misuse of the options still
     * throws {@see PaylinkValidationException}: that is a bug in the caller, not
     * a bad link.
     *
     * @param  array<string, mixed>|string  $link
     * @param  array<string, mixed>  $options
     */
    public function isValid(array | string $link, array $options): bool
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
    private function hashTokenFrom(array $options): string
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
    private function contextFrom(array $options): SignatureContext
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
    private function signatureV1(array $params, string $hashToken): string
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
    private function assertExpectedState(array $params, array $options): void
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
            authCode: $params['auth_code'] ?? null,
            cardToken: $params['card_token'] ?? null,
        );
    }

    /**
     * The link's query parameters as one value each. A parameter the signatures
     * or the `state` depend on that appears twice is refused: a link that repeats
     * one could verify against one value and be acted on with another.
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
     * Read a string link: drop a `#fragment`, take what follows the first `?` (or
     * the whole string when it has none) and decode the `name=value` pairs the way
     * a browser reads a query string. The values are not read with `parse_str`:
     * it rewrites dots and brackets in names, and could turn a repeated name into
     * an array.
     *
     * PHP does that to every query string it receives, so `invoice.status`,
     * `invoice+status` and `invoice[id` reach `$_GET` and a framework's
     * `query()` as `invoice_status` and `invoice_id`, while this method reads
     * the name as sent. A link is refused when a name PHP registers as a
     * parameter the verifier reads differs from the name as sent: what the
     * signature verified and what the application reads would be two different
     * values. Two different names that register to one parameter are refused
     * for the same reason.
     *
     * @return array<int, array{0: string, 1: string}>
     *
     * @throws PaylinkSignatureException
     */
    private function pairsFromString(string $link): array
    {
        $withoutFragment = explode('#', $link, 2)[0];
        $query = str_contains($withoutFragment, '?')
            ? substr($withoutFragment, (int) strpos($withoutFragment, '?') + 1)
            : $withoutFragment;

        $pairs = [];

        foreach (preg_split('/[' . preg_quote($this->argSeparators(), '/') . ']/', $query) ?: [] as $segment) {
            if ($segment === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $segment, 2), 2, '');
            $name = urldecode($name);
            $registered = $this->registeredName($name) ?? $this->nameBeforeBracket($name);

            if ($registered !== $name && in_array($registered, self::SINGLE_VALUE_PARAMETERS, true)) {
                $this->refuse("Return link has a name PHP reads as the \"{$registered}\" parameter.");
            }

            $pairs[] = [$name, urldecode($value)];
        }

        return $pairs;
    }

    /**
     * The top-level name PHP registers for a query name: the one a framework's
     * `query()` and `$_GET` hold it under. PHP's own parser answers, so the rules
     * (dots, spaces and an unmatched `[` become `_`, leading spaces go, a NUL cuts
     * the name, and brackets, nested or not, make it an array under the part before
     * the first `[`) are never a copy that can drift. Null when PHP drops the name:
     * one with more `[` than `max_input_nesting_level` allows is dropped, and the
     * drop also deletes any `$_GET` entry already registered under the part before
     * its first `[`. The `[` are counted first, so the parser is never called on a
     * name that would make it emit a warning.
     */
    private function registeredName(string $name): ?string
    {
        if (substr_count($name, '[') > (int) ini_get('max_input_nesting_level')) {
            return null;
        }

        parse_str(urlencode($name) . '=', $registered);
        $key = array_key_first($registered);

        return $key === null ? null : (string) $key;
    }

    /**
     * The name PHP registers for the part of a name before its first `[`: the
     * `$_GET` entry that PHP deletes when it drops the whole name. That part holds
     * no bracket, so it cannot nest and the parser cannot warn on it.
     */
    private function nameBeforeBracket(string $name): ?string
    {
        $position = strpos($name, '[');

        if ($position === false) {
            return null;
        }

        parse_str(urlencode(substr($name, 0, $position)) . '=', $registered);
        $key = array_key_first($registered);

        return $key === null ? null : (string) $key;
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
