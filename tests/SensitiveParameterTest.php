<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkConnectionException;
use GetPayin\Paylink\Core\Exceptions\PaylinkSignatureException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\Http\CurlTransport;
use GetPayin\Paylink\Tests\Support\FakeTransport;

const TRACE_HASH_TOKEN = 'trace_hash_token_9f8e7d6c';

/**
 * Every argument of every frame of an exception's trace, as one text, the way a
 * log or an error page would print it.
 */
function traceArguments(Throwable $error): string
{
    $text = '';

    foreach ($error->getTrace() as $frame) {
        $text .= print_r($frame['args'] ?? [], true);
    }

    return $text;
}

describe('the hash token in an exception trace', function (): void {
    beforeEach(function (): void {
        $this->previousIgnoreArgs = (string) ini_set('zend.exception_ignore_args', '0');
    });

    afterEach(function (): void {
        ini_set('zend.exception_ignore_args', $this->previousIgnoreArgs);
    });

    it('is not in the trace of a webhook that fails verification', function (): void {
        $payload = [...serverWebhook('invoice.paid, message null'), 'signature_v2' => 'AAAA'];

        try {
            makeClient(new FakeTransport, 'other_hash_token')->webhooks->verify($payload, TRACE_HASH_TOKEN);
        } catch (PaylinkSignatureException $error) {
            expect($error->getTrace())->not->toBeEmpty()
                ->and(traceArguments($error))->not->toContain(TRACE_HASH_TOKEN);

            return;
        }

        $this->fail('Expected a PaylinkSignatureException.');
    });

    it('is not in the trace of a webhook that fails the version 1 check', function (): void {
        $payload = withoutV2(serverWebhook('invoice.paid, message null'));
        $payload['signature'] = 'AAAA';

        try {
            makeClient(new FakeTransport, 'other_hash_token')->webhooks->verify($payload, TRACE_HASH_TOKEN, requireSignatureV2: false);
        } catch (PaylinkSignatureException $error) {
            expect(traceArguments($error))->not->toContain(TRACE_HASH_TOKEN);

            return;
        }

        $this->fail('Expected a PaylinkSignatureException.');
    });

    it('is not in the trace of a return link option that is refused', function (): void {
        try {
            makeClient(new FakeTransport)->returnLinks->verify('https://shop.example.com/return?success=1', [
                'context' => 'redirect',
                'hashToken' => TRACE_HASH_TOKEN,
                'unknownOption' => true,
            ]);
        } catch (PaylinkValidationException $error) {
            expect(traceArguments($error))->not->toContain(TRACE_HASH_TOKEN);

            return;
        }

        $this->fail('Expected a PaylinkValidationException.');
    });

    it('does not hold the address or the body of a request that cannot connect', function (): void {
        try {
            (new CurlTransport)->send('POST', 'http://127.0.0.1:1/records?signature=url_secret_77', [], '{"card_number":"body_secret_88"}', 2000);
        } catch (PaylinkConnectionException $error) {
            expect($error->getTrace())->not->toBeEmpty()
                ->and(traceArguments($error))->not->toContain('url_secret_77')->not->toContain('body_secret_88');

            return;
        }

        $this->fail('Expected a PaylinkConnectionException.');
    });
});
