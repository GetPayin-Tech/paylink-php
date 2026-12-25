<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkConflictException;
use GetPayin\Paylink\Core\Exceptions\PaylinkNotFoundException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const PRODUCT_RAW = [
    'id' => '6f1c2a9b8d3e4', 'name' => 'Coffee beans 1 kg', 'description' => 'Whole beans', 'price' => 12345,
    'currency' => 'USD', 'unit' => 'Box', 'images' => ['https://cdn.example.com/beans.png'],
    'external_reference' => 'sku-1001', 'created_at' => '2026-12-24T10:00:00Z', 'updated_at' => '2026-12-24T11:00:00Z',
];

const PRODUCT_MAPPED = [
    'id' => '6f1c2a9b8d3e4', 'name' => 'Coffee beans 1 kg', 'description' => 'Whole beans', 'price' => 12345,
    'currency' => 'USD', 'unit' => 'Box', 'images' => ['https://cdn.example.com/beans.png'],
    'externalReference' => 'sku-1001', 'createdAt' => '2026-12-24T10:00:00Z', 'updatedAt' => '2026-12-24T11:00:00Z',
];

/**
 * @param  array<string, mixed>  $body
 */
function recordsAnswer(array $body, int $status = 200): Response
{
    return new Response($status, (string) json_encode($body));
}

/**
 * @return array{0: PaylinkClient, 1: FakeTransport}
 */
function recordsClient(Response ...$responses): array
{
    $transport = new FakeTransport(...$responses);

    return [makeClient($transport, 'test_hash_token_abc123'), $transport];
}

describe('products->list', function (): void {
    it('maps the page and the meta and signs the query', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => [PRODUCT_RAW], 'meta' => ['current_page' => 2, 'last_page' => 3, 'per_page' => 20, 'total' => 47]]));

        $page = $client->products->list(['page' => 2]);

        expect($page)->toBe(['data' => [PRODUCT_MAPPED], 'meta' => ['currentPage' => 2, 'lastPage' => 3, 'perPage' => 20, 'total' => 47]])
            ->and($transport->lastRequest()['method'])->toBe('GET')
            ->and($transport->lastRequest()['body'])->toBeNull()
            ->and($transport->lastRequest()['headers'])->not->toHaveKey('Content-Type')
            ->and(queryOf($transport->lastRequest()['url'])['token'])->toBe('public_token');
    });

    it('percent-encodes a search and a signature so plus, slash and equals survive', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => [], 'meta' => []]));

        $client->products->list(['search' => 'a+b/c=d e&f']);

        $raw = (string) parse_url($transport->lastRequest()['url'], PHP_URL_QUERY);
        $params = queryOf($transport->lastRequest()['url']);

        expect($params['search'])->toBe('a+b/c=d e&f')
            ->and($raw)->toContain('search=a%2Bb%2Fc%3Dd')
            ->and($raw)->not->toMatch('/signature_v2=[^&]*[+\/=]/')
            ->and($params['signature_v2'])->toMatch('/^[A-Za-z0-9+\/]+=*$/');
    });

    it('refuses an unusable page before sending', function (mixed $page): void {
        [$client, $transport] = recordsClient(recordsAnswer([]));

        expect(fn () => $client->products->list(['page' => $page]))->toThrow(PaylinkValidationException::class)
            ->and($transport->requests)->toBeEmpty();
    })->with([0, -1, 1.5, '2']);

    it('retries a transient failure, because a read is safe to repeat', function (): void {
        [$client, $transport] = recordsClient(
            recordsAnswer(['success' => false], 503),
            recordsAnswer(['success' => true, 'data' => [], 'meta' => []]),
        );

        $client->products->list();

        expect($transport->requests)->toHaveCount(2);
    });
});

describe('products->create', function (): void {
    it('posts a signed JSON body with the price as an integer and maps the product', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => PRODUCT_RAW], 201));

        $product = $client->products->create([
            'name' => 'Coffee beans 1 kg', 'price' => 12345, 'currency' => 'USD',
            'images' => ['https://cdn.example.com/beans.png'], 'externalReference' => 'sku-1001',
        ]);
        $body = $transport->lastBody();

        expect($product)->toBe(PRODUCT_MAPPED)
            ->and($transport->lastRequest()['method'])->toBe('POST')
            ->and($transport->lastRequest()['url'])->toBe('https://api.test/api/v2/integration/products')
            ->and($transport->lastRequest()['body'])->toContain('"price":12345')
            ->and($body['images'])->toBe(['https://cdn.example.com/beans.png'])
            ->and($body['external_reference'])->toBe('sku-1001')
            ->and($body)->toHaveKey('signature_v2')
            ->and($body)->not->toHaveKey('signature');
    });

    it('keeps a price of zero and an empty images list in the body', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => PRODUCT_RAW]));

        $client->products->create(['name' => 'Free', 'price' => 0, 'currency' => 'USD', 'images' => []]);

        expect($transport->lastRequest()['body'])->toContain('"price":0')->toContain('"images":[]');
    });

    it('refuses a price that is not whole minor units', function (mixed $price): void {
        [$client, $transport] = recordsClient(recordsAnswer([]));

        try {
            $client->products->create(['name' => 'X', 'price' => $price, 'currency' => 'USD']);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe('price')
                ->and($transport->requests)->toBeEmpty();
        }
    })->with([12.5, -1, 1_000_000_000_000, 123.45, '100', null]);

    it('refuses more than eight images', function (): void {
        [$client] = recordsClient(recordsAnswer([]));
        $images = array_map(static fn (int $n): string => "https://cdn.example.com/{$n}.png", range(0, 8));

        expect(fn () => $client->products->create(['name' => 'X', 'price' => 1, 'currency' => 'USD', 'images' => $images]))->toThrow(PaylinkValidationException::class);
    });

    it('throws a 422 with the field errors GetPayIn named', function (): void {
        [$client] = recordsClient(recordsAnswer([
            'success' => false, 'message' => 'The given data was invalid.',
            'errors' => ['external_reference' => ['Another product in your company already uses this external_reference.']],
        ], 422));

        try {
            $client->products->create(['name' => 'X', 'price' => 1, 'currency' => 'USD', 'externalReference' => 'dup']);
            $this->fail('A PaylinkApiException was expected.');
        } catch (PaylinkApiException $error) {
            expect($error->status)->toBe(422)
                ->and($error->errors)->toHaveKey('external_reference');
        }
    });
});

describe('products->retrieve, update and delete', function (): void {
    it('retrieves one product with its id in the path and signed', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => PRODUCT_RAW]));

        expect($client->products->retrieve('6f1c2a9b8d3e4'))->toBe(PRODUCT_MAPPED)
            ->and(parse_url($transport->lastRequest()['url'], PHP_URL_PATH))->toBe('/api/v2/integration/products/6f1c2a9b8d3e4');
    });

    it('encodes an id that is not path safe', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => PRODUCT_RAW]));

        $client->products->retrieve('a/b c');

        expect(parse_url($transport->lastRequest()['url'], PHP_URL_PATH))->toBe('/api/v2/integration/products/a%2Fb%20c');
    });

    it('refuses a blank id so it never addresses the collection', function (string $id): void {
        [$client, $transport] = recordsClient(recordsAnswer([]));

        expect(fn () => $client->products->delete($id))->toThrow(PaylinkValidationException::class)
            ->and($transport->requests)->toBeEmpty();
    })->with(['', '   ']);

    it('patches only the fields given', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => PRODUCT_RAW]));

        $client->products->update('6f1c2a9b8d3e4', ['name' => 'Renamed']);

        expect($transport->lastRequest()['method'])->toBe('PATCH')
            ->and(array_keys($transport->lastBody()))->toEqualCanonicalizing(['name', 'token', 'signature_v2']);
    });

    it('refuses an update that sends no field', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer([]));

        expect(fn () => $client->products->update('6f1c2a9b8d3e4', []))->toThrow(PaylinkValidationException::class)
            ->and($transport->requests)->toBeEmpty();
    });

    it('deletes with the signature in the query and no body', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => ['deleted' => true]]));

        expect($client->products->delete('6f1c2a9b8d3e4'))->toBe(['deleted' => true])
            ->and($transport->lastRequest()['method'])->toBe('DELETE')
            ->and($transport->lastRequest()['body'])->toBeNull()
            ->and(queryOf($transport->lastRequest()['url']))->toHaveKeys(['token', 'signature_v2']);
    });

    it('does not retry a delete or an update after a 5xx', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => false], 503), recordsAnswer(['success' => false], 503), recordsAnswer(['success' => true, 'data' => []]));

        expect(fn () => $client->products->delete('p1'))->toThrow(PaylinkApiException::class)
            ->and(fn () => $client->products->update('p1', ['name' => 'X']))->toThrow(PaylinkApiException::class)
            ->and($transport->requests)->toHaveCount(2);
    });

    it('throws PaylinkNotFoundException on 404 with GetPayIn\'s message', function (): void {
        [$client] = recordsClient(recordsAnswer(['success' => false, 'message' => 'Product not found.'], 404));

        try {
            $client->products->retrieve('missing');
            $this->fail('A PaylinkNotFoundException was expected.');
        } catch (PaylinkNotFoundException $error) {
            expect($error->getMessage())->toBe('Product not found.');
        }
    });

    it('throws PaylinkConflictException on a 409 delete and exposes the message', function (): void {
        [$client] = recordsClient(recordsAnswer(['success' => false, 'message' => 'This product is still used by a pay request.'], 409));

        try {
            $client->products->delete('p1');
            $this->fail('A PaylinkConflictException was expected.');
        } catch (PaylinkConflictException $error) {
            expect($error->getMessage())->toBe('This product is still used by a pay request.');
        }
    });
});

describe('products statistics', function (): void {
    $range = ['from' => '2026-12-01', 'to' => '2026-12-24', 'timezone' => 'Africa/Cairo'];

    it('maps stats with a series', function () use ($range): void {
        [$client] = recordsClient(recordsAnswer(['success' => true, 'data' => [
            'range' => $range, 'products' => 12, 'added' => 3, 'series' => [['period_start' => '2026-12-01', 'added' => 2], ['period_start' => '2026-12-02', 'added' => 1]],
        ]]));

        expect($client->products->stats(['from' => '2026-12-01', 'to' => '2026-12-24', 'granularity' => 'day']))->toBe([
            'range' => $range, 'products' => 12, 'added' => 3,
            'series' => [['periodStart' => '2026-12-01', 'added' => 2], ['periodStart' => '2026-12-02', 'added' => 1]],
        ]);
    });

    it('leaves the series out when the answer has none', function () use ($range): void {
        [$client] = recordsClient(recordsAnswer(['success' => true, 'data' => ['range' => $range, 'products' => 12, 'added' => 3]]));

        expect($client->products->stats())->not->toHaveKey('series');
    });

    it('maps one product stats with decimals in the quantity and money in minor units', function () use ($range): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => [
            'range' => $range, 'pay_requests' => 4, 'quantity_sold' => 7.5,
            'revenue' => [['currency' => 'USD', 'amount' => 123450], ['currency' => 'EGP', 'amount' => 5000]],
            'first_sold_at' => '2026-12-02', 'last_sold_at' => null,
        ]]));

        $stats = $client->products->retrieveStats('6f1c2a9b8d3e4');

        expect($stats['quantitySold'])->toBe(7.5)
            ->and($stats['revenue'])->toBe([['currency' => 'USD', 'amount' => 123450], ['currency' => 'EGP', 'amount' => 5000]])
            ->and($stats['firstSoldAt'])->toBe('2026-12-02')
            ->and($stats['lastSoldAt'])->toBeNull()
            ->and(parse_url($transport->lastRequest()['url'], PHP_URL_PATH))->toBe('/api/v2/integration/products/6f1c2a9b8d3e4/stats');
    });

    it('maps the top list with each product in full', function () use ($range): void {
        [$client] = recordsClient(recordsAnswer(['success' => true, 'data' => [
            'range' => $range, 'limit' => 10,
            'products' => [['product' => PRODUCT_RAW, 'quantity_sold' => 9, 'revenue' => [['currency' => 'USD', 'amount' => 1]]]],
        ]]));

        $top = $client->products->top();

        expect($top['products'][0]['product'])->toBe(PRODUCT_MAPPED)
            ->and($top['products'][0]['quantitySold'])->toBe(9)
            ->and($top['limit'])->toBe(10);
    });

    it('refuses a top limit outside 1 to 10', function (mixed $limit): void {
        [$client] = recordsClient(recordsAnswer([]));

        expect(fn () => $client->products->top(['limit' => $limit]))->toThrow(PaylinkValidationException::class);
    })->with([0, 11, 2.5]);

    it('refuses a date that is neither a string nor a date object', function (): void {
        [$client] = recordsClient(recordsAnswer([]));

        expect(fn () => $client->products->stats(['from' => 20261201]))->toThrow(PaylinkValidationException::class);
    });

    it('reads a date object as its UTC calendar day', function (): void {
        [$client, $transport] = recordsClient(recordsAnswer(['success' => true, 'data' => ['range' => ['timezone' => 'UTC']]]));

        $client->products->stats(['from' => new DateTimeImmutable('2026-12-01 23:30:00-05:00')]);

        expect(queryOf($transport->lastRequest()['url'])['from'])->toBe('2026-12-02');
    });
});
