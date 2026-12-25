<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Config;
use GetPayin\Paylink\Core\Http\RequestExecutor;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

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
