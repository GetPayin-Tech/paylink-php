<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Http;

use GetPayin\Paylink\Core\Concerns\LogsAction;
use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeAlreadySubmittedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeUnconfirmedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkConflictException;
use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Exceptions\PaylinkException;
use GetPayin\Paylink\Core\Exceptions\PaylinkIdempotencyKeyException;
use GetPayin\Paylink\Core\Exceptions\PaylinkNotFoundException;
use GetPayin\Paylink\Core\Exceptions\PaylinkOutcomeUnknownException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Version;
use JsonException;
use Psr\Log\LoggerInterface;

/**
 * Executes a request against the integration API and returns the `data` payload
 * of the success envelope (or the whole decoded body when there is no `data`
 * key). Throws {@see PaylinkApiException} for non-success responses and
 * {@see PaylinkConnectionException} for network/timeout failures.
 *
 * Retries transient failures (429, 5xx, connection errors) with exponential
 * backoff and full jitter, honoring `Retry-After` when the server sends it. A
 * request is only ever replayed when doing so cannot double-charge: GETs,
 * requests carrying an `Idempotency-Key`, and calls explicitly flagged
 * `replaySafe`. A bare `vcc.charge` or `cards.charge` is NEVER retried. The
 * resources pass a key only to endpoints that honor it; settle, void and
 * reverse never carry one, so they are never replayed.
 *
 * An `Idempotency-Key` GetPayIn would refuse (not printable ASCII, or longer
 * than 64 characters) is refused here with {@see PaylinkValidationException}
 * before anything is sent.
 */
final class RequestExecutor
{
    use LogsAction;

    private const RETRY_MAX_DELAY_MS = 8_000;

    /** The longest `Idempotency-Key` the API accepts, counted in characters. */
    public const MAX_IDEMPOTENCY_KEY_LENGTH = 64;

    /**
     * The sentence GetPayIn gives, in English whatever the request language,
     * when a charge repeats an idempotency key whose first attempt was recorded
     * without a paid result. GetPayIn always sends it in English.
     */
    private const CHARGE_ALREADY_SUBMITTED_MESSAGE = 'This charge was already submitted with the same idempotency key.';

    /**
     * A key a header can carry unchanged: printable ASCII (0x21 to 0x7E), with
     * spaces allowed only between visible characters, because a client strips
     * them from the ends of a header value and the key sent would differ from the
     * key held. `\z` rather than `$`, which would also accept a trailing newline.
     */
    private const IDEMPOTENCY_KEY_PATTERN = '/^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?\z/';

    public function __construct(private readonly Config $config) {}

    public function execute(RequestOptions $options): mixed
    {
        return $this->answer($options)->body;
    }

    /**
     * Execute a request like {@see execute()}, keeping the HTTP status of the
     * successful answer beside its body, for a caller that has to carry the real
     * status into an error of its own.
     */
    public function answer(RequestOptions $options): Answer
    {
        $this->assertIdempotencyKey($options->idempotencyKey);

        return $this->logTimedAction(
            sprintf('%s %s', $options->method, $options->path),
            fn (): Answer => $this->run($options),
        );
    }

    protected function logger(): LoggerInterface
    {
        return $this->config->logger;
    }

    /**
     * The attempt/retry loop behind {@see execute()}. Retries are logged at
     * warning; an exhausted transient failure at error. Non-retryable client
     * errors are re-thrown for the caller to handle without logging.
     */
    private function run(RequestOptions $options): Answer
    {
        $maxAttempts = $this->isReplaySafe($options) ? $this->config->maxRetries + 1 : 1;

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->attempt($options);
            } catch (PaylinkException $error) {
                if ($attempt >= $maxAttempts || ! $this->isTransient($error)) {
                    if ($this->isTransient($error)) {
                        $this->logError('Request failed after exhausting retries', $this->errorContext($options, $error, $attempt));
                    }

                    throw $error;
                }

                $delayMs = $this->backoffMs($error, $attempt);
                $this->logWarning('Request failed; retrying', $this->errorContext($options, $error, $attempt) + ['delay_ms' => $delayMs]);
                $this->sleepMs($delayMs);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function errorContext(RequestOptions $options, PaylinkException $error, int $attempt): array
    {
        return [
            'method' => $options->method,
            'path' => $options->path,
            'attempt' => $attempt,
            'error' => $error::class,
            'status' => $error instanceof PaylinkApiException ? $error->status : null,
        ];
    }

    /**
     * Execute a request whose successful response is a JSON object, returning it
     * as an associative array. Every integration endpoint returns an object, so
     * resources use this to keep their result mapping typed.
     *
     * @return array<string, mixed>
     */
    public function object(RequestOptions $options): array
    {
        $data = $this->execute($options);

        if (! is_array($data)) {
            throw new PaylinkException('Expected a JSON object in the PayLink API response.');
        }

        return $data;
    }

    /** The User-Agent sent on every request. */
    public static function userAgent(): string
    {
        return 'paylink-php/' . Version::VALUE . ' php/' . PHP_VERSION;
    }

    /**
     * Whether replaying this request is safe. Reads are always safe; writes are
     * only safe when the server can dedupe them via an idempotency key.
     */
    private function isReplaySafe(RequestOptions $options): bool
    {
        return $options->replaySafe ?? ($options->method === 'GET' || $this->hasIdempotencyKey($options));
    }

    /**
     * Whether the request carries a usable `Idempotency-Key`. GetPayIn treats a
     * blank one as no key, so a blank key neither makes a retry safe nor is sent.
     */
    private function hasIdempotencyKey(RequestOptions $options): bool
    {
        return $options->idempotencyKey !== null && trim($options->idempotencyKey) !== '';
    }

    /**
     * Refuse an `Idempotency-Key` that cannot be sent as written or that the
     * server would refuse, before anything is sent. A blank key is no key and
     * passes. The limit is 64 characters.
     *
     * @throws PaylinkValidationException
     */
    private function assertIdempotencyKey(?string $key): void
    {
        if ($key === null || trim($key) === '') {
            return;
        }

        if (preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key) !== 1) {
            throw new PaylinkValidationException(
                'The idempotency key must be printable ASCII, with no space or control character at either end.',
                'idempotencyKey',
            );
        }

        if (strlen($key) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            throw new PaylinkValidationException(
                'The idempotency key must not exceed ' . self::MAX_IDEMPOTENCY_KEY_LENGTH . ' characters.',
                'idempotencyKey',
            );
        }
    }

    /** Whether the failure is worth another attempt (429, 5xx, or a connection error). */
    private function isTransient(PaylinkException $error): bool
    {
        if ($error instanceof PaylinkConnectionException) {
            return true;
        }

        if ($error instanceof PaylinkOutcomeUnknownException) {
            return false;
        }

        if ($error instanceof PaylinkApiException) {
            return $error->status === 429 || $error->status >= 500;
        }

        return false;
    }

    /**
     * Exponential backoff with full jitter, bounded by RETRY_MAX_DELAY_MS. A
     * server-sent `Retry-After` wins over the computed delay.
     */
    private function backoffMs(PaylinkException $error, int $attempt): int
    {
        if ($error instanceof PaylinkApiException && $error->retryAfterMs !== null) {
            return min($error->retryAfterMs, self::RETRY_MAX_DELAY_MS);
        }

        $ceiling = (int) min($this->config->retryBaseDelayMs * (2 ** ($attempt - 1)), self::RETRY_MAX_DELAY_MS);

        return $ceiling > 0 ? (int) (mt_rand(0, $ceiling * 1000) / 1000) : 0;
    }

    private function sleepMs(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /** Send one request and map the response onto the success envelope or an error. */
    private function attempt(RequestOptions $options): Answer
    {
        $url = $this->buildUrl($options->path, $options->query);

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => self::userAgent(),
        ];
        $body = null;

        if (in_array($options->method, ['POST', 'PATCH'], true)) {
            $headers['Content-Type'] = 'application/json';
            $body = json_encode($options->body ?? (object) [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if ($options->idempotencyKey !== null && $this->hasIdempotencyKey($options)) {
            $headers['Idempotency-Key'] = $options->idempotencyKey;
        }

        $response = $this->config->transport->send(
            $options->method,
            $url,
            $headers,
            $body,
            $this->config->timeoutMs,
        );

        $parsed = $this->safeJsonParse($response->body);

        if (is_array($parsed) && ! array_is_list($parsed) && in_array($response->status, $options->acceptStatuses, true)) {
            return new Answer($response->status, $parsed);
        }

        $mode = $options->onMalformedSuccess ?? ($options->method === 'GET' ? MalformedSuccess::Read : MalformedSuccess::Lenient);

        if ($response->isSuccessful() && $this->isFailureEnvelope($parsed) && $this->movesMoney($mode)) {
            throw $this->toMalformedSuccess($mode, $response->status, $parsed, 'with `success` false');
        }

        if (! $response->isSuccessful() || $this->isFailureEnvelope($parsed)) {
            throw $this->toApiError(
                $response->status,
                $parsed,
                $response->body,
                $this->parseRetryAfter($response->header('Retry-After')),
            );
        }

        $result = $this->successResult($options, $parsed);

        if (! $this->isObjectAnswer($options, $mode, $parsed, $result)) {
            throw $this->toMalformedSuccess($mode, $response->status, $parsed ?? $response->body);
        }

        $missing = $this->missingFields($options, $result);

        if ($missing !== []) {
            throw $this->toMalformedSuccess($mode, $response->status, $parsed, 'with a `data` object that lacks ' . implode(', ', array_map(fn (string $field): string => "`{$field}`", $missing)));
        }

        return new Answer($response->status, $result);
    }

    /**
     * The required fields a successful `data` object does not carry: absent, or
     * `null` or not a scalar, which the resources would read as `0` or `''`.
     *
     * @return list<string>
     */
    private function missingFields(RequestOptions $options, mixed $data): array
    {
        if ($options->requiredFields === [] || ! is_array($data)) {
            return [];
        }

        return array_values(array_filter(
            $options->requiredFields,
            fn (string $field): bool => ! is_scalar($data[$field] ?? null),
        ));
    }

    /** Whether the mode belongs to a call that may have moved money. */
    private function movesMoney(MalformedSuccess $mode): bool
    {
        return $mode === MalformedSuccess::ChargeUnconfirmed || $mode === MalformedSuccess::OutcomeUnknown;
    }

    /**
     * The error for a 2xx answer that is not a usable success: not a JSON object
     * holding a `data` object (the default `$problem`), or a body with `success`
     * false. A charge says the card may have been charged, a settle, void,
     * reverse or refund says the outcome is unknown, and a read is a plain error.
     * All carry the real status.
     */
    private function toMalformedSuccess(MalformedSuccess $mode, int $status, mixed $raw, string $problem = 'with a body that is not a JSON object with its data'): PaylinkApiException
    {
        $what = "The GetPayIn API answered {$status} {$problem}";

        return match ($mode) {
            MalformedSuccess::ChargeUnconfirmed => new PaylinkChargeUnconfirmedException(
                "{$what}, so the outcome of the call is unknown and the charge may have gone through. Check your records or the webhook before you charge again.",
                $status,
                null,
                $raw,
            ),
            MalformedSuccess::OutcomeUnknown => new PaylinkOutcomeUnknownException(
                "{$what}, so the outcome of the call is unknown and it may have taken effect. Check the payment with checkStatus or the webhook before you repeat it.",
                $status,
                null,
                $raw,
            ),
            MalformedSuccess::Read, MalformedSuccess::Lenient => new PaylinkApiException(
                "{$what}.",
                $status,
                null,
                $raw,
            ),
        };
    }

    /** What a successful answer resolves with: the whole envelope, its `data`, or the whole body. */
    private function successResult(RequestOptions $options, mixed $parsed): mixed
    {
        if ($options->envelope) {
            return $parsed;
        }

        if (is_array($parsed) && array_key_exists('data', $parsed)) {
            return $parsed['data'];
        }

        return $parsed;
    }

    /**
     * Whether a successful answer is usable. `Lenient` takes any array. The other
     * modes need a JSON object that holds a `data` object: a list (an empty one
     * included, which is what `{}` decodes to), a scalar, no `data` and a null
     * `data` all fail. A `Read` envelope answer may hold a list in `data`, which
     * is what a list call returns.
     */
    private function isObjectAnswer(RequestOptions $options, MalformedSuccess $mode, mixed $parsed, mixed $result): bool
    {
        if ($mode === MalformedSuccess::Lenient) {
            return is_array($result);
        }

        if (! is_array($parsed) || array_is_list($parsed)) {
            return false;
        }

        $data = $parsed['data'] ?? null;

        if (! is_array($data)) {
            return false;
        }

        return ($mode === MalformedSuccess::Read && $options->envelope) || ! array_is_list($data);
    }

    /**
     * Join the base URL, path, and (optional) query string.
     *
     * @param  array<string, string>|null  $query
     */
    private function buildUrl(string $path, ?array $query): string
    {
        $url = $this->config->baseUrl . $path;

        if ($query === null || $query === []) {
            return $url;
        }

        return $url . '?' . http_build_query($query);
    }

    /** Decode a JSON body, returning null for an empty body and the raw text on parse failure. */
    private function safeJsonParse(string $text): mixed
    {
        if (trim($text) === '') {
            return null;
        }

        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $text;
        }
    }

    /** Whether a body is an application-level failure envelope (`{ success: false }`). */
    private function isFailureEnvelope(mixed $parsed): bool
    {
        return is_array($parsed) && array_key_exists('success', $parsed) && $parsed['success'] === false;
    }

    /** Convert a `Retry-After` header (delta-seconds or an HTTP date) to milliseconds. */
    private function parseRetryAfter(?string $value): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        if (is_numeric($value)) {
            return max(0, (int) ((float) $value * 1000));
        }

        $timestamp = strtotime($value);

        if ($timestamp !== false) {
            return max(0, ($timestamp - time()) * 1000);
        }

        return null;
    }

    /** Build a {@see PaylinkApiException} from the decoded error body. */
    private function toApiError(int $status, mixed $parsed, string $rawText, ?int $retryAfterMs): PaylinkApiException
    {
        $envelope = is_array($parsed) ? $parsed : [];
        $nestedData = isset($envelope['data']) && is_array($envelope['data']) ? $envelope['data'] : [];

        $message = $this->firstString($envelope['message'] ?? null, $nestedData['message'] ?? null)
            ?? "PayLink API request failed with status {$status}.";

        $errors = isset($envelope['errors']) && is_array($envelope['errors']) ? $envelope['errors'] : null;
        $raw = $parsed ?? $rawText;

        if ($status === 404) {
            return new PaylinkNotFoundException($message, $status, $errors, $raw, $retryAfterMs);
        }

        if ($status === 409) {
            return new PaylinkConflictException($message, $status, $errors, $raw, $retryAfterMs);
        }

        if ($status === 422 && ($envelope['unconfirmed'] ?? null) === true) {
            return new PaylinkChargeUnconfirmedException($message, $status, $errors, $raw, $retryAfterMs);
        }

        $keyReason = $status === 422 ? $this->firstErrorOf($errors, 'idempotency_key') : null;

        if ($keyReason !== null) {
            return new PaylinkIdempotencyKeyException($keyReason, $status, $errors, $raw, $retryAfterMs);
        }

        if ($status === 422 && $message === self::CHARGE_ALREADY_SUBMITTED_MESSAGE && ($errors === null || $errors === [])) {
            return new PaylinkChargeAlreadySubmittedException($message, $status, $errors, $raw, $retryAfterMs);
        }

        return new PaylinkApiException($message, $status, $errors, $raw, $retryAfterMs);
    }

    /**
     * The first message GetPayIn gave for one field, or null when it gave none.
     *
     * @param  array<string, mixed>|null  $errors
     */
    private function firstErrorOf(?array $errors, string $field): ?string
    {
        $value = $errors[$field] ?? null;

        if (is_array($value)) {
            return $this->firstString(...array_values($value));
        }

        return $this->firstString($value);
    }

    /** The first non-empty string among the arguments, or null. */
    private function firstString(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }
}
