<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

const PRODUCT_RAW = [
    'id' => '6f1c2a9b8d3e4', 'name' => 'Coffee beans 1 kg', 'description' => 'Whole beans', 'price' => 12345,
    'currency' => 'USD', 'unit' => 'Box', 'images' => ['https://cdn.example.com/beans.png'],
    'external_reference' => 'sku-1001', 'created_at' => '2026-12-24T10:00:00Z', 'updated_at' => '2026-12-24T11:00:00Z',
];

const CUSTOMER_RAW = [
    'id' => 'c9d8e7f6a5b4', 'display_name' => 'Jane Doe', 'first_name' => 'Jane', 'last_name' => 'Doe', 'contact_name' => null,
    'email' => 'jane@example.com', 'phone' => '+201000000000', 'website' => null, 'vat_number' => null, 'currency' => 'EGP',
    'external_reference' => 'cust-7', 'created_at' => '2026-12-24T10:00:00Z', 'updated_at' => '2026-12-24T11:00:00Z',
];

/*
 * The SDK is framework-agnostic, so the suite runs on PHPUnit's base TestCase
 * (Pest's default) — no Laravel application is booted.
 */
uses(TestCase::class)->in(__DIR__);

/**
 * @return array<string, array{0: array<string, mixed>}>
 */
function goldenCases(): array
{
    $json = json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-signatures.json'), true);
    $cases = [];

    foreach ($json['cases'] as $case) {
        $case['hashToken'] = $json['hashToken'];
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

/**
 * @param  array<int, string>  $endpoints
 * @return array<string, array{0: array<string, mixed>}>
 */
function goldenCasesFor(array $endpoints): array
{
    return array_filter(goldenCases(), static fn (array $row): bool => in_array($row[0]['endpoint'], $endpoints, true));
}

/**
 * The version 2 vectors, computed by GetPayIn's own signing code,
 * stored in tests/fixtures/golden-signatures-v2.json.
 *
 * @return array<string, mixed>
 */
function goldenV2(): array
{
    static $golden = null;

    return $golden ??= json_decode((string) file_get_contents(__DIR__ . '/fixtures/golden-signatures-v2.json'), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * A webhook exactly as GetPayIn sends it, both signatures included.
 *
 * @return array<string, mixed>
 */
function serverWebhook(string $namePrefix): array
{
    foreach (goldenV2()['webhooks'] as $webhook) {
        if (str_starts_with($webhook['name'], $namePrefix)) {
            return [...$webhook['payload'], 'signature' => $webhook['signature'], 'signature_v2' => $webhook['signature_v2']];
        }
    }

    throw new RuntimeException("No server webhook fixture starts with: {$namePrefix}");
}

/**
 * The same webhook as a version 1 only delivery.
 *
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function withoutV2(array $payload): array
{
    unset($payload['signature_v2']);

    return $payload;
}

/**
 * The first golden request whose name starts with the prefix.
 *
 * @return array<string, mixed>
 */
function goldenRequestStartingWith(string $prefix): array
{
    foreach (goldenV2()['requests'] as $case) {
        if (str_starts_with($case['name'], $prefix)) {
            return $case;
        }
    }

    throw new RuntimeException("No golden request starts with: {$prefix}");
}

/**
 * The query parameters of a URL, decoded one by one. PHP's `parse_str` is not
 * used: it rewrites dots in names.
 *
 * @return array<string, string>
 */
function queryOf(string $url): array
{
    $params = [];

    foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
        if ($pair !== '') {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $params[urldecode($name)] = urldecode($value);
        }
    }

    return $params;
}

/**
 * @param  array<string, mixed>  $body
 */
function recordsAnswer(array $body, int $status = 200): Response
{
    return new Response($status, (string) json_encode($body));
}

/**
 * A client over a transport that answers with the given responses in order.
 *
 * @return array{0: PaylinkClient, 1: FakeTransport}
 */
function recordsClient(Response ...$responses): array
{
    $transport = new FakeTransport(...$responses);

    return [makeClient($transport, 'test_hash_token_abc123'), $transport];
}

function makeExecutor(FakeTransport $transport, int $maxRetries = 2, ?LoggerInterface $logger = null): RequestExecutor
{
    return new RequestExecutor(Config::resolve(
        publicToken: 'public_token',
        hashToken: 'secret',
        baseUrl: 'https://api.test',
        maxRetries: $maxRetries,
        transport: $transport,
        retryBaseDelayMs: 0,
        logger: $logger,
    ));
}

function makeClient(FakeTransport $transport, string $hashToken = 'secret', ?LoggerInterface $logger = null): PaylinkClient
{
    return new PaylinkClient(
        publicToken: 'public_token',
        hashToken: $hashToken,
        baseUrl: 'https://api.test',
        transport: $transport,
        retryBaseDelayMs: 0,
        logger: $logger,
    );
}
