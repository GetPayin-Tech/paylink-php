<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;

const PAY_EARLY_ANSWER = ['success' => true, 'data' => [
    'checkout_url' => 'https://pay/checkout', 'mandate_id' => 'M1', 'invoice_id' => 90, 'intent' => 'remaining',
    'amount' => 45000, 'currency' => 'EGP', 'cycle' => 4, 'expires_at' => '2026-12-25T11:00:00Z',
]];

it('signs only the mandate and sends the intent beside the signature', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(PAY_EARLY_ANSWER));
    $expected = array_values(array_filter(goldenV2()['mandates'], static fn (array $m): bool => $m['action'] === 'pay-early'))[0];

    $result = $client->recurring->payEarly($expected['mandate'], 'remaining');

    expect($transport->lastRequest()['url'])->toBe("https://api.test/api/v2/integration/recurring/{$expected['mandate']}/pay-early")
        ->and($transport->lastBody())->toBe(['token' => 'public_token', 'intent' => 'remaining', 'signature' => $expected['signature'], 'signature_v2' => $expected['signature_v2']])
        ->and($result)->toBe([
            'checkoutUrl' => 'https://pay/checkout', 'mandateId' => 'M1', 'invoiceId' => 90, 'intent' => 'remaining',
            'amount' => 45000, 'currency' => 'EGP', 'cycle' => 4, 'expiresAt' => '2026-12-25T11:00:00Z',
        ]);
});

it('signs the same for either intent, because the intent is not signed', function (): void {
    [$first, $firstTransport] = recordsClient(recordsAnswer(PAY_EARLY_ANSWER));
    [$second, $secondTransport] = recordsClient(recordsAnswer(PAY_EARLY_ANSWER));

    $first->recurring->payEarly('M1', 'next');
    $second->recurring->payEarly('M1', 'remaining');

    expect($firstTransport->lastBody()['signature_v2'])->toBe($secondTransport->lastBody()['signature_v2']);
});

it('refuses an unknown intent before sending', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(PAY_EARLY_ANSWER));

    try {
        $client->recurring->payEarly('M1', 'all');
        $this->fail('A PaylinkValidationException was expected.');
    } catch (PaylinkValidationException $error) {
        expect($error->field)->toBe('intent')
            ->and($transport->requests)->toBeEmpty();
    }
});

it('throws PaylinkApiException with the message and does not retry', function (int $status): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => false, 'data' => ['message' => 'Not available.']], $status), recordsAnswer(PAY_EARLY_ANSWER));

    try {
        $client->recurring->payEarly('M1', 'next');
        $this->fail('A PaylinkApiException was expected.');
    } catch (PaylinkApiException $error) {
        expect($error->status)->toBe($status)
            ->and($error->getMessage())->toBe('Not available.')
            ->and($transport->requests)->toHaveCount(1);
    }
})->with([403, 422]);

it('does not retry after a 5xx', function (): void {
    [$client, $transport] = recordsClient(recordsAnswer(['success' => false], 503), recordsAnswer(PAY_EARLY_ANSWER));

    expect(fn () => $client->recurring->payEarly('M1', 'next'))->toThrow(PaylinkApiException::class)
        ->and($transport->requests)->toHaveCount(1);
});
