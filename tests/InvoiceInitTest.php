<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Internal\FieldOrders;
use GetPayin\Paylink\Core\Internal\SignRequest;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const PAYER = ['firstName' => 'John', 'lastName' => 'Doe', 'email' => 'john@example.com'];
const ORDER = ['orderTitle' => 'Gold Plan', 'orderAmount' => 250, 'currency' => 'USD'];

/**
 * @param  array<string, mixed>  $data
 * @return array{0: PaylinkClient, 1: FakeTransport}
 */
function initClient(array $data = ['checkout_url' => 'https://pay/c', 'invoice_id' => 7, 'expires_at' => '2026-12-25T10:00:00Z']): array
{
    $transport = new FakeTransport(FakeTransport::ok($data), FakeTransport::ok($data));

    return [makeClient($transport, goldenV2()['hashToken']), $transport];
}

describe('without the new fields', function (): void {
    it('sends exactly the body and signatures it always sent', function (): void {
        [$client, $transport] = initClient();

        $client->invoices->create([...PAYER, ...ORDER]);
        $body = $transport->lastBody();

        expect(array_keys($body))->toEqualCanonicalizing(['currency', 'email', 'first_name', 'last_name', 'order_amount', 'order_title', 'signature', 'signature_v2', 'token']);
    });

    it('keeps the version 1 signature the unchanged request always had', function (): void {
        [$client, $transport] = initClient();

        $client->invoices->create([
            'firstName' => 'John', 'lastName' => 'Doe', 'email' => 'john@example.com', 'orderTitle' => 'Gold Plan',
            'orderAmount' => 250, 'address' => '1 Main St', 'city' => 'Cairo', 'country' => 'EG', 'state' => 'C',
            'currency' => 'USD', 'redirectionUrl' => 'https://shop.example.com/return',
            'webhookUrl' => 'https://shop.example.com/webhook', 'orderDetails' => 'note', 'paymentMode' => 'authorize',
        ]);

        expect($transport->lastBody()['signature'])->toBe('HpF+SI9LirGLrMLvVeFVbgxg4P+reftqQoBd3PEGc9M=');
    });

    it('keeps the signatures of the golden init with every unsigned extra', function (): void {
        $case = goldenRequestStartingWith('init with every field');
        [$client, $transport] = initClient();

        $client->invoices->create($case['sdkInput']);

        expect($transport->lastBody()['signature'])->toBe($case['signature'])
            ->and($transport->lastBody()['signature_v2'])->toBe($case['signature_v2']);
    });
});

describe('with a customer', function (): void {
    it('needs no payer fields and sends customer_id', function (): void {
        [$client, $transport] = initClient();

        $client->invoices->create(['customerId' => '8a2b4c6d8e0f1', ...ORDER]);

        expect($transport->lastBody()['customer_id'])->toBe('8a2b4c6d8e0f1');
    });

    it('still requires each payer field when there is no customerId', function (string $field): void {
        [$client, $transport] = initClient();
        $params = [...PAYER, ...ORDER];
        unset($params[$field]);

        try {
            $client->invoices->create($params);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe($field)
                ->and($transport->requests)->toBeEmpty();
        }
    })->with(['firstName', 'lastName', 'email']);

    it('treats a blank customerId as absent: not sent, and the payer is required', function (): void {
        [$client, $transport] = initClient();

        $client->invoices->create([...PAYER, ...ORDER, 'customerId' => '   ']);

        expect($transport->lastBody())->not->toHaveKey('customer_id')
            ->and(fn () => $client->invoices->create(['customerId' => "\u{200B}", ...ORDER]))->toThrow(PaylinkValidationException::class);
    });

    it('signs customer_id last in version 1, after order_details', function (): void {
        $with = SignRequest::build(FieldOrders::invoiceCreate(), [...PAYER, ...ORDER, 'orderDetails' => 'note', 'customerId' => 'cust1'], 'pub', 'k');
        $values = ['John', 'Doe', 'john@example.com', 'Gold Plan', '250', 'USD', 'note', 'cust1'];

        expect($with['signature'])->toBe(Signature::build($values, 'k'));
    });
});

describe('with items', function (): void {
    $items = [['productId' => '8c3f1e7a2b9d4', 'quantity' => 2], ['productId' => '5d2a9c7e1f3b8', 'quantity' => 1]];

    it('sends the list and needs no order fields and no currency', function () use ($items): void {
        [$client, $transport] = initClient();

        $client->invoices->create([...PAYER, 'items' => $items]);
        $body = $transport->lastBody();

        expect($body['items'])->toBe([['product_id' => '8c3f1e7a2b9d4', 'quantity' => 2], ['product_id' => '5d2a9c7e1f3b8', 'quantity' => 1]])
            ->and($body)->not->toHaveKey('order_title')
            ->and($body)->not->toHaveKey('currency');
    });

    it('signs the items after every other field in version 1, one id and one quantity per entry', function () use ($items): void {
        $body = SignRequest::build(FieldOrders::invoiceCreate(), [...PAYER, 'items' => $items, 'orderDetails' => 'note'], 'pub', 'k');
        $values = ['John', 'Doe', 'john@example.com', 'note', '8c3f1e7a2b9d4', '2', '5d2a9c7e1f3b8', '1'];

        expect($body['signature'])->toBe(Signature::build($values, 'k'));
    });

    it('refuses orderTitle and orderAmount next to items', function (string $field) use ($items): void {
        [$client, $transport] = initClient();

        try {
            $client->invoices->create([...PAYER, 'items' => $items, $field => 'x']);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe($field)
                ->and($transport->requests)->toBeEmpty();
        }
    })->with(['orderTitle', 'orderAmount']);

    it('requires the order fields when there are no items', function (string $field): void {
        [$client] = initClient();
        $params = [...PAYER, ...ORDER];
        unset($params[$field]);

        try {
            $client->invoices->create($params);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe($field);
        }
    })->with(['orderTitle', 'orderAmount', 'currency']);

    it('refuses a list GetPayIn would refuse before sending', function (array $bad): void {
        [$client, $transport] = initClient();

        try {
            $client->invoices->create([...PAYER, 'items' => $bad]);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe('items')
                ->and($transport->requests)->toBeEmpty();
        }
    })->with([
        'an empty list' => [[]],
        '51 entries' => [array_fill(0, 51, ['productId' => 'p', 'quantity' => 1])],
        'a zero quantity' => [[['productId' => 'p', 'quantity' => 0]]],
        'a quantity over 10000' => [[['productId' => 'p', 'quantity' => 10001]]],
        'a decimal quantity' => [[['productId' => 'p', 'quantity' => 1.5]]],
        'a text quantity' => [[['productId' => 'p', 'quantity' => '2']]],
        'a blank product id' => [[['productId' => '  ', 'quantity' => 1]]],
        'a missing product id' => [[['quantity' => 1]]],
        'a product id over 64 characters' => [[['productId' => str_repeat('p', 65), 'quantity' => 1]]],
        'an entry that is not a list item' => [['p']],
        'a keyed list' => [['a' => ['productId' => 'p', 'quantity' => 1]]],
    ]);

    it('counts the product id length in characters, not bytes', function (): void {
        [$client] = initClient();

        $client->invoices->create([...PAYER, 'items' => [['productId' => str_repeat("\u{00E9}", 64), 'quantity' => 1]]]);

        expect(true)->toBeTrue();
    });

    it('accepts 1 and 50 entries and the largest quantity', function (): void {
        [$client] = initClient();

        $client->invoices->create([...PAYER, 'items' => [['productId' => 'p', 'quantity' => 10000]]]);
        $client->invoices->create([...PAYER, 'items' => array_map(static fn (int $n): array => ['productId' => "p{$n}", 'quantity' => 1], range(0, 49))]);

        expect(true)->toBeTrue();
    });
});

describe('the unsigned fields', function (): void {
    it('sends installments, the consent text, the mode and the reference without signing them', function (): void {
        [$client, $transport] = initClient();

        $client->invoices->create([
            ...PAYER, ...ORDER, 'installmentsEnabled' => true, 'installments' => 6, 'tokenize' => true, 'mode' => 'fields',
            'tokenizationConsentText' => 'I agree.', 'externalReference' => 'order-12', 'returnState' => 'Ab12_-xyz',
        ]);
        $body = $transport->lastBody();
        $client->invoices->create([...PAYER, ...ORDER]);
        $plain = $transport->lastBody();

        expect($body)->toMatchArray([
            'installments_enabled' => '1', 'installments' => '6', 'tokenize' => '1', 'mode' => 'fields',
            'tokenization_consent_text' => 'I agree.', 'external_reference' => 'order-12', 'return_state' => 'Ab12_-xyz',
        ])->and($body['signature'])->toBe($plain['signature'])
            ->and($body['signature_v2'])->toBe($plain['signature_v2']);
    });

    it('sends the external reference as text even when given as a number', function (): void {
        [$client, $transport] = initClient();

        $client->invoices->create([...PAYER, ...ORDER, 'externalReference' => 1057]);

        expect($transport->lastBody()['external_reference'])->toBe('1057');
    });

    it('never trims return_state, and trims the other unsigned text', function (): void {
        $body = SignRequest::build(FieldOrders::invoiceCreate(), [...PAYER, ...ORDER, 'returnState' => ' keep-me ', 'externalReference' => ' ref '], 'pub', 'k');

        expect($body['return_state'])->toBe(' keep-me ')
            ->and($body['external_reference'])->toBe('ref');
    });

    it('refuses installments outside 2 to 24 or missing when enabled', function (mixed $installments): void {
        [$client] = initClient();

        expect(fn () => $client->invoices->create([...PAYER, ...ORDER, 'installmentsEnabled' => true, 'installments' => $installments]))->toThrow(PaylinkValidationException::class);
    })->with([1, 25, 2.5, '6', null]);

    it('requires the consent text to keep a card with hosted fields', function (): void {
        [$client, $transport] = initClient();

        expect(fn () => $client->invoices->create([...PAYER, ...ORDER, 'tokenize' => true, 'mode' => 'fields']))->toThrow(PaylinkValidationException::class)
            ->and($transport->requests)->toBeEmpty();

        $client->invoices->create([...PAYER, ...ORDER, 'tokenize' => true]);

        expect($transport->requests)->toHaveCount(1);
    });
});

describe('the result', function (): void {
    it('returns externalReference, tokenizationId and the fields block', function (): void {
        [$client] = initClient([
            'checkout_url' => 'https://pay/c', 'invoice_id' => 7, 'expires_at' => '2026-12-25T10:00:00Z',
            'external_reference' => 'order-12', 'tokenization_id' => 'tkz_1',
            'fields' => ['client_token' => 'ct', 'sdk_url' => 'https://pay/sdk.js', 'origin' => 'https://shop.example.com', 'expires_at' => '2026-12-25T10:00:00Z'],
        ]);

        expect($client->invoices->create([...PAYER, ...ORDER]))->toBe([
            'checkoutUrl' => 'https://pay/c', 'invoiceId' => 7, 'expiresAt' => '2026-12-25T10:00:00Z',
            'externalReference' => 'order-12', 'tokenizationId' => 'tkz_1',
            'fields' => ['clientToken' => 'ct', 'sdkUrl' => 'https://pay/sdk.js', 'origin' => 'https://shop.example.com', 'expiresAt' => '2026-12-25T10:00:00Z'],
        ]);
    });

    it('leaves the optional fields out when GetPayIn returns none', function (): void {
        [$client] = initClient();

        expect($client->invoices->create([...PAYER, ...ORDER]))->toBe(['checkoutUrl' => 'https://pay/c', 'invoiceId' => 7, 'expiresAt' => '2026-12-25T10:00:00Z']);
    });
});
