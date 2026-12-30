<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeAlreadySubmittedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeUnconfirmedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkIdempotencyKeyException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\Response;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const VCC_CHARGED = ['success' => true, 'data' => ['invoice_id' => 5, 'invoice_number' => 'INV-5', 'amount' => 246, 'currency' => 'USD', 'paid_status' => 'PAID']];

const VCC_CARD = [
    'firstName' => 'Sam', 'lastName' => 'Smith', 'cardNumber' => '4111111111111111', 'cardExpiryMonth' => '12',
    'cardExpiryYear' => '2030', 'country' => 'EG', 'address' => '5 Nile St', 'city' => 'Cairo',
];

/**
 * @return array{0: PaylinkClient, 1: FakeTransport}
 */
function vccClient(Response ...$responses): array
{
    $transport = new FakeTransport(...$responses);

    return [makeClient($transport, goldenV2()['hashToken']), $transport];
}

describe('vcc->charge', function (): void {
    it('reads amount as an integer in hundredths of the major unit, the same value GetPayIn sent', function (): void {
        [$client] = vccClient(recordsAnswer(['success' => true, 'data' => ['amount' => 10000] + VCC_CHARGED['data']], 201));

        expect($client->vcc->charge([...VCC_CARD, 'currencyId' => 1, 'price' => '100.00', 'product' => 'Widget'])['amount'])->toBe(10000);
    });

    it('refuses a 202 even with every field of a paid charge, and never retries it', function (?string $key): void {
        [$client, $transport] = vccClient(recordsAnswer(VCC_CHARGED, 202), recordsAnswer(VCC_CHARGED, 201));

        try {
            $client->vcc->charge([...VCC_CARD, 'currencyId' => 1, 'price' => '100.00', 'product' => 'Widget'], $key);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe(202)
                ->and($error->getMessage())->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with(['no key' => [null], 'a key' => ['key-1']]);

    it('without items sends the body and signatures it always sent', function (): void {
        [$client, $transport] = vccClient(recordsAnswer(VCC_CHARGED, 201));

        $result = $client->vcc->charge([...VCC_CARD, 'currencyId' => 1, 'price' => '100.00', 'product' => 'Widget']);
        $body = $transport->lastBody();

        expect(array_keys($body))->toEqualCanonicalizing(['first_name', 'last_name', 'currency_id', 'price', 'product', 'card_number', 'card_expiry_month', 'card_expiry_year', 'country', 'address', 'city', 'token', 'signature', 'signature_v2'])
            ->and($body['signature'])->toBe(Signature::build(['Sam', 'Smith', '1', '100.00', 'Widget', '4111111111111111', '12', '2030', 'EG', '5 Nile St', 'Cairo'], goldenV2()['hashToken']))
            ->and($result)->toBe(['invoiceId' => 5, 'invoiceNumber' => 'INV-5', 'amount' => 246, 'currency' => 'USD', 'paidStatus' => 'PAID']);
    });

    it('with items sends the list and needs no price, product or currencyId', function (): void {
        [$client, $transport] = vccClient(recordsAnswer(VCC_CHARGED, 201));

        $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p1', 'quantity' => 2]]]);
        $body = $transport->lastBody();

        expect($body['items'])->toBe([['product_id' => 'p1', 'quantity' => 2]])
            ->and($body)->not->toHaveKeys(['price', 'product', 'currency_id']);
    });

    it('with items still accepts a currencyId', function (): void {
        [$client, $transport] = vccClient(recordsAnswer(VCC_CHARGED, 201));

        $client->vcc->charge([...VCC_CARD, 'currencyId' => 1, 'items' => [['productId' => 'p1', 'quantity' => 1]]]);

        expect($transport->lastBody()['currency_id'])->toBe('1');
    });

    it('signs the items after the United States state block', function (): void {
        [$client, $transport] = vccClient(recordsAnswer(VCC_CHARGED, 201));

        $client->vcc->charge([...VCC_CARD, 'country' => 'US', 'usState' => 'NY', 'postalCode' => '10001', 'items' => [['productId' => 'p1', 'quantity' => 2]]]);

        expect($transport->lastBody()['signature'])->toBe(Signature::build(
            ['Sam', 'Smith', '4111111111111111', '12', '2030', 'US', '5 Nile St', 'Cairo', 'NY', '10001', 'p1', '2'],
            goldenV2()['hashToken'],
        ));
    });

    it('refuses price and product next to items', function (string $field): void {
        [$client, $transport] = vccClient(recordsAnswer([]));

        try {
            $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p1', 'quantity' => 1]], $field => 'x']);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe($field)
                ->and($transport->requests)->toBeEmpty();
        }
    })->with(['price', 'product']);

    it('requires currencyId, price and product without items', function (string $missing): void {
        [$client] = vccClient(recordsAnswer([]));
        $params = [...VCC_CARD, 'currencyId' => 1, 'price' => '5', 'product' => 'P'];
        unset($params[$missing]);

        try {
            $client->vcc->charge($params);
            $this->fail('A PaylinkValidationException was expected.');
        } catch (PaylinkValidationException $error) {
            expect($error->field)->toBe($missing);
        }
    })->with(['currencyId', 'price', 'product']);

    it('retries with the caller key and refuses a reused key with a different request', function (): void {
        [$client, $transport] = vccClient(
            recordsAnswer(['success' => false], 503),
            recordsAnswer(VCC_CHARGED, 201),
            recordsAnswer(['success' => false, 'errors' => ['idempotency_key' => ['This Idempotency-Key was already used for a different request.']]], 422),
        );
        $items = [['productId' => 'p1', 'quantity' => 1]];

        $client->vcc->charge([...VCC_CARD, 'items' => $items], 'v-1');

        expect(array_column(array_column($transport->requests, 'headers'), 'Idempotency-Key'))->toBe(['v-1', 'v-1'])
            ->and(fn () => $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p2', 'quantity' => 1]]], 'v-1'))->toThrow(PaylinkIdempotencyKeyException::class);
    });

    it('does not retry a charge with no key', function (): void {
        [$client, $transport] = vccClient(recordsAnswer(['success' => false], 503), recordsAnswer(VCC_CHARGED, 201));

        expect(fn () => $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p1', 'quantity' => 1]]]))->toThrow(PaylinkApiException::class)
            ->and($transport->requests)->toHaveCount(1);
    });

    it('maps the already-submitted answer, with GetPayIn\'s fields list, and never retries it', function (): void {
        $message = 'This charge was already submitted with the same idempotency key.';
        [$client, $transport] = vccClient(recordsAnswer(['success' => false, 'message' => $message, 'fields' => []], 422), recordsAnswer(VCC_CHARGED, 201));

        try {
            $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p1', 'quantity' => 1]]], 'v-2');
            $this->fail('A PaylinkChargeAlreadySubmittedException was expected.');
        } catch (PaylinkChargeAlreadySubmittedException $error) {
            expect($error->status)->toBe(422)
                ->and($error->getMessage())->toBe($message)
                ->and($transport->requests)->toHaveCount(1);
        }
    });

    it('maps charge_unconfirmed to its own exception and never retries it, with or without a key', function (?string $key): void {
        $message = 'The bank did not answer, so the card may have been charged.';
        [$client, $transport] = vccClient(
            recordsAnswer(['success' => false, 'message' => $message, 'fields' => [], 'unconfirmed' => true, 'code' => 'charge_unconfirmed'], 422),
            recordsAnswer(VCC_CHARGED, 201),
        );

        try {
            $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p1', 'quantity' => 1]]], $key);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error)->toBeInstanceOf(PaylinkApiException::class)
                ->and($error)->not->toBeInstanceOf(PaylinkChargeAlreadySubmittedException::class)
                ->and($error->status)->toBe(422)
                ->and($error->getMessage())->toBe($message)
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with([null, 'v-3']);

    it('throws PaylinkChargeUnconfirmedException for a 2xx answer that is not a JSON object, with the real status, and never retries it', function (string $body, int $status, ?string $key): void {
        [$client, $transport] = vccClient(new Response($status, $body), recordsAnswer(VCC_CHARGED, 201));

        try {
            $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p1', 'quantity' => 1]]], $key);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe($status)
                ->and($error->getMessage())->toContain('outcome')->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with([
        'html, no key' => ['<html>ok</html>', 200, null],
        'html, key' => ['<html>ok</html>', 200, 'v-4'],
        'empty, key' => ['', 201, 'v-4'],
        'a list' => ['[1,2]', 200, 'v-4'],
        'a string' => ['"done"', 200, 'v-4'],
    ]);

    it('refuses a 200 whose success is not true, with the real status, and never retries it', function (array $envelope): void {
        [$client, $transport] = vccClient(recordsAnswer($envelope, 200), recordsAnswer(VCC_CHARGED, 201));

        try {
            $client->vcc->charge([...VCC_CARD, 'currencyId' => 1, 'price' => '100.00', 'product' => 'Widget']);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe(200)
                ->and($error->getMessage())->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with([
        'success missing' => [['data' => VCC_CHARGED['data']]],
        'success a string' => [['success' => '1', 'data' => VCC_CHARGED['data']]],
    ]);

    it('refuses a completed charge whose amount or invoice_id is not a whole number', function (string $field, mixed $value): void {
        [$client, $transport] = vccClient(recordsAnswer(['success' => true, 'data' => [$field => $value] + VCC_CHARGED['data']], 201), recordsAnswer(VCC_CHARGED, 201));

        try {
            $client->vcc->charge([...VCC_CARD, 'currencyId' => 1, 'price' => '100.00', 'product' => 'Widget']);
            $this->fail('A PaylinkChargeUnconfirmedException was expected.');
        } catch (PaylinkChargeUnconfirmedException $error) {
            expect($error->status)->toBe(201)
                ->and($error->getMessage())->toContain("`{$field}`")->toContain('may have gone through')
                ->and($transport->requests)->toHaveCount(1);
        }
    })->with(function (): iterable {
        foreach (['amount', 'invoice_id'] as $field) {
            foreach (['text' => 'abc', 'a decimal' => '12.5', 'a float with a fraction' => 12.5, 'empty' => '', 'true' => true] as $kind => $value) {
                yield "{$field} {$kind}" => [$field, $value];
            }
        }
    });

    it('reads a whole number sent as digits or as a float without a fraction', function (mixed $amount, mixed $invoice): void {
        [$client] = vccClient(recordsAnswer(['success' => true, 'data' => ['amount' => $amount, 'invoice_id' => $invoice] + VCC_CHARGED['data']], 201));

        $result = $client->vcc->charge([...VCC_CARD, 'currencyId' => 1, 'price' => '100.00', 'product' => 'Widget']);

        expect($result['amount'])->toBe(10000)->and($result['invoiceId'])->toBe(5);
    })->with([
        'digits' => ['10000', '5'],
        'floats' => [10000.0, 5.0],
    ]);

    it('keeps a plain decline a PaylinkApiException', function (): void {
        [$client] = vccClient(recordsAnswer(['success' => false, 'message' => 'Card declined.', 'fields' => []], 422));

        try {
            $client->vcc->charge([...VCC_CARD, 'items' => [['productId' => 'p1', 'quantity' => 1]]]);
            $this->fail('A PaylinkApiException was expected.');
        } catch (PaylinkApiException $error) {
            expect($error::class)->toBe(PaylinkApiException::class);
        }
    });
});
