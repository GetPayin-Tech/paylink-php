<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeAlreadySubmittedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkChargeUnconfirmedException;
use GetPayin\Paylink\Core\Exceptions\PaylinkConflictException;
use GetPayin\Paylink\Core\Exceptions\PaylinkIdempotencyKeyException;
use GetPayin\Paylink\Core\Exceptions\PaylinkNotFoundException;
use GetPayin\Paylink\Core\Http\RequestOptions;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const ALREADY_SUBMITTED = 'This charge was already submitted with the same idempotency key.';

/**
 * Run one request that GetPayIn answers with the given error and return what
 * was thrown.
 *
 * @param  array<string, mixed>  $body
 */
function thrownFor(int $status, array $body, ?string $key = null): PaylinkApiException
{
    $transport = new FakeTransport(FakeTransport::fail($status, $body));

    try {
        makeExecutor($transport, maxRetries: 0)->execute(new RequestOptions('POST', '/x', body: [], idempotencyKey: $key));
    } catch (PaylinkApiException $error) {
        return $error;
    }

    throw new RuntimeException('Nothing was thrown.');
}

it('throws PaylinkNotFoundException for a 404 with GetPayIn\'s message', function (): void {
    $error = thrownFor(404, ['success' => false, 'message' => 'Product not found.']);

    expect($error)->toBeInstanceOf(PaylinkNotFoundException::class)
        ->and($error->getMessage())->toBe('Product not found.')
        ->and($error->isNotFound())->toBeTrue()
        ->and($error->status)->toBe(404);
});

it('throws PaylinkConflictException for a 409 with GetPayIn\'s message', function (): void {
    $error = thrownFor(409, ['success' => false, 'message' => 'This product is still used by a pay request.']);

    expect($error)->toBeInstanceOf(PaylinkConflictException::class)
        ->and($error->getMessage())->toBe('This product is still used by a pay request.')
        ->and($error->isIdempotencyConflict())->toBeTrue();
});

it('throws PaylinkIdempotencyKeyException for a 422 under idempotency_key, with the field message', function (mixed $errors): void {
    $error = thrownFor(422, ['success' => false, 'message' => 'The given data was invalid.', 'errors' => ['idempotency_key' => $errors]], 'k');

    expect($error)->toBeInstanceOf(PaylinkIdempotencyKeyException::class)
        ->and($error->getMessage())->toBe('The idempotency key was used for a different request.')
        ->and($error->isIdempotencyKeyRejected())->toBeTrue();
})->with([
    'a list' => [['The idempotency key was used for a different request.', 'Another sentence.']],
    'a string' => ['The idempotency key was used for a different request.'],
]);

it('keeps a 422 about another field a plain PaylinkApiException', function (): void {
    $error = thrownFor(422, ['success' => false, 'message' => 'Invalid.', 'errors' => ['email' => ['Bad email.']]]);

    expect($error::class)->toBe(PaylinkApiException::class)
        ->and($error->isIdempotencyKeyRejected())->toBeFalse();
});

it('throws PaylinkChargeAlreadySubmittedException for the exact repeat-charge answer with no field errors', function (): void {
    $error = thrownFor(422, ['success' => false, 'message' => ALREADY_SUBMITTED]);

    expect($error)->toBeInstanceOf(PaylinkChargeAlreadySubmittedException::class)
        ->and($error->getMessage())->toBe(ALREADY_SUBMITTED);
});

it('does not type a repeat-charge message that carries field errors or different words', function (array $body): void {
    expect(thrownFor(422, $body)::class)->toBe(PaylinkApiException::class);
})->with([
    'with errors' => [['success' => false, 'message' => ALREADY_SUBMITTED, 'errors' => ['price' => ['Bad.']]]],
    'with other words' => [['success' => false, 'message' => 'This charge was already submitted.']],
]);

it('throws PaylinkChargeUnconfirmedException for a 422 with unconfirmed true', function (): void {
    $error = thrownFor(422, ['success' => false, 'message' => 'The bank did not answer.', 'unconfirmed' => true]);

    expect($error)->toBeInstanceOf(PaylinkChargeUnconfirmedException::class)
        ->and($error->getMessage())->toBe('The bank did not answer.');
});

it('does not type unconfirmed on any other status', function (): void {
    expect(thrownFor(400, ['success' => false, 'message' => 'x', 'unconfirmed' => true])::class)->toBe(PaylinkApiException::class);
});

it('keeps every typed error a PaylinkApiException', function (): void {
    foreach ([PaylinkNotFoundException::class, PaylinkConflictException::class, PaylinkIdempotencyKeyException::class, PaylinkChargeAlreadySubmittedException::class, PaylinkChargeUnconfirmedException::class] as $class) {
        expect(is_subclass_of($class, PaylinkApiException::class))->toBeTrue($class);
    }
});

it('never retries a repeated or unconfirmed charge', function (int $status, array $body): void {
    $transport = new FakeTransport(FakeTransport::fail($status, $body), FakeTransport::ok(['ok' => 1]));

    expect(fn () => makeExecutor($transport)->execute(new RequestOptions('POST', '/x', body: [], idempotencyKey: 'k')))->toThrow(PaylinkApiException::class)
        ->and($transport->requests)->toHaveCount(1);
})->with([
    'already submitted' => [422, ['success' => false, 'message' => ALREADY_SUBMITTED]],
    'unconfirmed' => [422, ['success' => false, 'message' => 'x', 'unconfirmed' => true]],
]);
