<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Tests\Support\FakeTransport;

/**
 * Every expectation comes from tests/fixtures/golden-signatures-v2.json, which
 * GetPayIn's own signing code produced. A
 * call passes a date object where an argument is the string `@date:YYYY-MM-DD`.
 */
function revivedDates(mixed $value): mixed
{
    if (is_string($value) && str_starts_with($value, '@date:')) {
        return new DateTimeImmutable(substr($value, 6) . 'T00:00:00Z');
    }

    return is_array($value) ? array_map(revivedDates(...), $value) : $value;
}

/**
 * The success answer each method needs so the SDK can map it.
 */
function recordAnswer(string $method): Response
{
    $range = ['from' => null, 'to' => null, 'timezone' => 'UTC'];

    return new Response(200, (string) json_encode(match ($method) {
        'list' => ['success' => true, 'data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0]],
        'delete' => ['success' => true, 'data' => ['deleted' => true]],
        'stats', 'retrieveStats' => ['success' => true, 'data' => ['range' => $range]],
        'top' => ['success' => true, 'data' => ['range' => $range, 'limit' => 10, 'products' => [], 'customers' => []]],
        default => ['success' => true, 'data' => []],
    }));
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

it('signs a products or customers call as GetPayIn does', function (array $case): void {
    $transport = new FakeTransport(recordAnswer($case['method']));
    $client = makeClient($transport, goldenV2()['hashToken']);
    $httpMethod = ['list' => 'GET', 'retrieve' => 'GET', 'stats' => 'GET', 'retrieveStats' => 'GET', 'top' => 'GET', 'create' => 'POST', 'update' => 'PATCH', 'delete' => 'DELETE'][$case['method']];

    $client->{$case['resource']}->{$case['method']}(...revivedDates($case['args']));

    $request = $transport->lastRequest();
    $carried = $case['transport'] === 'query' ? queryOf($request['url']) : $transport->lastBody();
    $token = $carried['token'];
    $signature = $carried['signature_v2'];
    unset($carried['token'], $carried['signature_v2']);

    expect($request['method'])->toBe($httpMethod)
        ->and($request['url'])->toContain('/api/v2/integration/')
        ->and($token)->toBe('public_token')
        ->and($signature)->toBe($case['signature_v2'])
        ->and($carried)->toEqual($case['sent'])
        ->and($carried)->not->toHaveKey('signature');
})->with(array_map(static fn (array $case): array => [$case], goldenV2()['records']));
