<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\Exceptions\PaylinkSignatureException;
use GetPayin\Paylink\Core\Exceptions\PaylinkValidationException;
use GetPayin\Paylink\Core\ReturnLinks;
use GetPayin\Paylink\Core\Signature;
use GetPayin\Paylink\Core\SignatureContext;
use GetPayin\Paylink\Tests\Support\FakeTransport;

/**
 * The links below were built by GetPayIn's own code (stored in
 * tests/fixtures/golden-signatures-v2.json), including the parameters it adds
 * outside the signatures.
 *
 * @return array<string, mixed>
 */
function goldenLink(string $prefix): array
{
    foreach (goldenV2()['returnLinks'] as $link) {
        if (str_starts_with($link['name'], $prefix)) {
            return $link;
        }
    }

    throw new RuntimeException("No golden return link starts with: {$prefix}");
}

function returnLinks(string $hashToken = 'test_hash_token_abc123'): ReturnLinks
{
    return makeClient(new FakeTransport, $hashToken)->returnLinks;
}

function withoutParameter(string $url, string $parameter): string
{
    return (string) preg_replace('/[?&]$/', '', (string) preg_replace('/([?&])' . $parameter . '=[^&]*&?/', '$1', $url));
}

/**
 * @return array<string, array{0: array<string, mixed>}>
 */
function goldenLinkCases(): array
{
    $cases = [];

    foreach (goldenV2()['returnLinks'] as $link) {
        $cases[$link['name']] = [$link];
    }

    return $cases;
}

describe('against links GetPayIn built', function (): void {
    it('verifies a link under signature_v2', function (array $case): void {
        $link = returnLinks()->verify($case['url'], ['context' => $case['context']]);

        expect($link->signatureVersion)->toBe(2)
            ->and($link->success)->toBe((int) $case['fields']['success'] === 1)
            ->and($link->invoiceId)->toBe((int) $case['fields']['invoice_id'])
            ->and($link->invoiceStatus)->toBe($case['fields']['invoice_status'])
            ->and($link->message)->toBe($case['fields']['message'] ?? '')
            ->and($link->externalReference)->toBe(isset($case['fields']['external_reference']) ? (string) $case['fields']['external_reference'] : null)
            ->and($link->state)->toBe($case['unsigned']['state'] ?? null)
            ->and($link->unverifiedAuthCode)->toBe($case['unsigned']['auth_code'] ?? null)
            ->and($link->unverifiedCardToken)->toBe($case['unsigned']['card_token'] ?? null);
    })->with(goldenLinkCases());

    it('verifies a link under signature when signature_v2 is absent and version 1 is allowed', function (array $case): void {
        $link = returnLinks()->verify(withoutParameter($case['url'], 'signature_v2'), [
            'context' => $case['context'],
            'requireSignatureV2' => false,
        ]);

        expect($link->signatureVersion)->toBe(1)
            ->and($link->invoiceId)->toBe((int) $case['fields']['invoice_id'])
            ->and($link->message)->toBeNull()
            ->and($link->unverifiedMessage)->toBe($case['fields']['message'] ?? '')
            ->and($link->externalReference)->toBeNull();
    })->with(goldenLinkCases());

    it('accepts the query string alone and the parameters as an array', function (): void {
        $case = goldenLink('redirect, paid, with an external_reference');
        parse_str((string) parse_url($case['url'], PHP_URL_QUERY), $parameters);

        foreach ([substr($case['url'], (int) strpos($case['url'], '?') + 1), $parameters] as $input) {
            expect(returnLinks()->isValid($input, ['context' => 'redirect']))->toBeTrue();
        }
    });

    it('accepts the context as an enum case', function (): void {
        $case = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->isValid($case['url'], ['context' => SignatureContext::Redirect]))->toBeTrue();
    });

    it('ignores the parameters the merchant put on its own address', function (): void {
        $case = goldenLink('redirect, paid, with an auth code');

        expect($case['url'])->toContain('order=5')
            ->and(returnLinks()->isValid($case['url'], ['context' => 'redirect']))->toBeTrue();
    });

    it('verifies an app deep link whose empty message was dropped from the query', function (): void {
        $case = goldenLink('app deep link');

        expect($case['url'])->not->toContain('message=')
            ->and(returnLinks()->verify($case['url'], ['context' => 'app_return'])->message)->toBe('');
    });

    it('is wired to the client hash token', function (): void {
        $case = goldenLink('redirect, declined');

        expect(returnLinks()->isValid($case['url'], ['context' => 'redirect']))->toBeTrue()
            ->and(returnLinks()->isValid($case['url'], ['context' => 'redirect', 'hashToken' => 'other']))->toBeFalse();
    });
});

describe('refusals', function (): void {
    it('refuses a link verified for the wrong context', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->isValid($paid['url'], ['context' => 'app_return']))->toBeFalse()
            ->and(returnLinks()->isValid(goldenLink('app return link')['url'], ['context' => 'redirect']))->toBeFalse();
    });

    it('refuses a changed signed field under both signatures', function (string $from, string $to): void {
        $paid = goldenLink('redirect, paid, with an external_reference');
        $changed = str_replace($from, $to, $paid['url']);

        expect($changed)->not->toBe($paid['url'])
            ->and(returnLinks()->isValid($changed, ['context' => 'redirect']))->toBeFalse()
            ->and(returnLinks()->isValid(withoutParameter($changed, 'signature_v2'), ['context' => 'redirect', 'requireSignatureV2' => false]))->toBeFalse();
    })->with([
        ['invoice_status=PAID', 'invoice_status=REFUNDED'],
        ['external_reference=1057', 'external_reference=1058'],
        ['invoice_id=4512', 'invoice_id=4513'],
        ['success=1', 'success=0'],
    ]);

    it('does not fall back to version 1 when signature_v2 is present but wrong', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->isValid((string) preg_replace('/signature_v2=[^&]*/', 'signature_v2=AAAA', $paid['url']), ['context' => 'redirect']))->toBeFalse();
    });

    it('refuses a link that lost signature_v2 unless version 1 is allowed', function (): void {
        $stripped = withoutParameter(goldenLink('redirect, paid, with an external_reference')['url'], 'signature_v2');

        expect(returnLinks()->isValid($stripped, ['context' => 'redirect']))->toBeFalse()
            ->and(returnLinks()->isValid($stripped, ['context' => 'redirect', 'requireSignatureV2' => true]))->toBeFalse()
            ->and(returnLinks()->isValid($stripped, ['context' => 'redirect', 'requireSignatureV2' => false]))->toBeTrue();
    });

    it('refuses a link with no signature at all', function (): void {
        returnLinks()->verify('https://shop.example.com/return?success=1&invoice_id=1&invoice_status=PAID', ['context' => 'redirect', 'requireSignatureV2' => false]);
    })->throws(PaylinkSignatureException::class);

    it('refuses a repeated signed parameter', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->isValid($paid['url'] . '&invoice_id=1', ['context' => 'redirect']))->toBeFalse()
            ->and(returnLinks()->isValid($paid['url'] . '&state=a&state=b', ['context' => 'redirect']))->toBeFalse();
    });

    it('refuses a version 1 link whose success is not 0 or 1', function (): void {
        $v1 = static fn (string $success): string => 'https://shop.example.com/return?' . http_build_query([
            'success' => $success,
            'invoice_id' => '4512',
            'invoice_status' => 'PAID',
            'message' => 'Payment successful',
            'signature' => Signature::build([$success, '4512', 'PAID', 'Payment successful'], 'test_hash_token_abc123'),
        ]);
        $options = ['context' => 'redirect', 'requireSignatureV2' => false];

        expect(returnLinks()->isValid($v1('1'), $options))->toBeTrue()
            ->and(returnLinks()->isValid($v1('2'), $options))->toBeFalse();
    });

    it('does not treat the unsigned parameters as signed', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');
        $changed = (string) preg_replace(['/auth_code=[^&]*/', '/card_token=[^&]*/'], ['auth_code=OTHER', 'card_token=OTHER'], $paid['url']);

        expect(returnLinks()->isValid($changed, ['context' => 'redirect']))->toBeTrue()
            ->and(returnLinks()->verify($changed, ['context' => 'redirect'])->unverifiedCardToken)->toBe('OTHER');
    });

    it('refuses a value that is not a single string or number for a parameter it reads', function (string $name): void {
        $case = goldenLink('redirect, paid, with an auth code');
        parse_str((string) parse_url($case['url'], PHP_URL_QUERY), $parameters);
        $parameters[$name] = [$parameters[$name] ?? 'x'];

        expect(returnLinks()->isValid($parameters, ['context' => 'redirect']))->toBeFalse();
    })->with(['state', 'auth_code', 'card_token', 'success', 'invoice_id', 'message', 'signature_v2']);

    it('refuses a boolean for a parameter it reads', function (): void {
        $case = goldenLink('redirect, paid, with an auth code');
        parse_str((string) parse_url($case['url'], PHP_URL_QUERY), $parameters);
        $parameters['state'] = true;

        expect(returnLinks()->isValid($parameters, ['context' => 'redirect']))->toBeFalse();
    });

    it('does not let an array state flatten into the expected state', function (): void {
        $case = goldenLink('redirect, paid, with an auth code');
        parse_str((string) parse_url($case['url'], PHP_URL_QUERY), $parameters);
        $parameters['state'] = ['abc', 'def'];

        expect(returnLinks()->isValid($parameters, ['context' => 'redirect', 'expectedState' => 'abc,def']))->toBeFalse();
    });

    it('refuses a version 2 link that lacks a core field', function (string $field): void {
        $fields = ['success' => '1', 'invoice_id' => '4512', 'invoice_status' => 'PAID', 'message' => 'Payment successful'];
        unset($fields[$field]);
        $signature = Signature::buildV2(SignatureContext::Redirect, $fields, 'test_hash_token_abc123');

        expect(returnLinks()->isValid([...$fields, 'signature_v2' => $signature], ['context' => 'redirect']))->toBeFalse();
    })->with(['success', 'invoice_id', 'invoice_status']);
});

describe('expectedState', function (): void {
    it('accepts a link whose state matches', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->isValid($paid['url'], ['context' => 'redirect', 'expectedState' => 'Zz09']))->toBeTrue();
    });

    it('refuses a link whose state differs or is missing', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->isValid($paid['url'], ['context' => 'redirect', 'expectedState' => 'Zz10']))->toBeFalse()
            ->and(returnLinks()->isValid((string) preg_replace('/&state=[^&]*/', '', $paid['url']), ['context' => 'redirect', 'expectedState' => 'Zz09']))->toBeFalse();
    });

    it('refuses a state that differs even when both signatures verify', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');
        $other = str_replace('state=Zz09', 'state=other', $paid['url']);

        expect(returnLinks()->isValid($other, ['context' => 'redirect']))->toBeTrue()
            ->and(returnLinks()->isValid($other, ['context' => 'redirect', 'expectedState' => 'Zz09']))->toBeFalse();
    });

    it('refuses a link when the expectedState key is present but holds nothing', function (mixed $expectedState): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->isValid($paid['url'], ['context' => 'redirect', 'expectedState' => $expectedState]))->toBeFalse()
            ->and(returnLinks()->isValid($paid['url'], ['context' => 'redirect']))->toBeTrue();
    })->with([null, '']);

    it('refuses an empty expectedState even when the link carries an empty state', function (): void {
        $emptyState = str_replace('state=Zz09', 'state=', goldenLink('redirect, paid, with an external_reference')['url']);

        expect($emptyState)->toEndWith('state=')
            ->and(returnLinks()->isValid($emptyState, ['context' => 'redirect']))->toBeTrue()
            ->and(returnLinks()->isValid($emptyState, ['context' => 'redirect', 'expectedState' => '']))->toBeFalse();
    });

    it('does not read state when none is expected', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        expect(returnLinks()->verify($paid['url'], ['context' => 'redirect'])->state)->toBe('Zz09');
    });
});

describe('the options', function (): void {
    it('refuses a missing or invalid context', function (mixed $context): void {
        returnLinks()->verify('success=1', ['context' => $context]);
    })->with([null, 'webhook', 'request', SignatureContext::Webhook])->throws(PaylinkValidationException::class);

    it('refuses an option it does not know, so a misspelled expectedState never skips the check', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference');

        returnLinks()->verify($paid['url'], ['context' => 'redirect', 'expectedstate' => 'Zz09']);
    })->throws(PaylinkValidationException::class);

    it('refuses an empty hashToken option', function (): void {
        returnLinks()->verify('success=1', ['context' => 'redirect', 'hashToken' => '']);
    })->throws(PaylinkValidationException::class);
});

describe('names PHP registers as a signed field', function (): void {
    it('refuses a name PHP would read as a signed or single-value parameter', function (string $extra): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];

        expect(returnLinks()->isValid($paid, ['context' => 'redirect']))->toBeTrue()
            ->and(returnLinks()->isValid($paid . '&' . $extra, ['context' => 'redirect']))->toBeFalse()
            ->and(fn () => returnLinks()->verify($paid . '&' . $extra, ['context' => 'redirect']))->toThrow(PaylinkSignatureException::class);
    })->with([
        'dot in invoice_status' => 'invoice.status=FAILED',
        'dot in external_reference' => 'external.reference=order-expensive',
        'dot in invoice_id' => 'invoice.id=999',
        'plus in invoice_status' => 'invoice+status=FAILED',
        'encoded space in invoice_id' => 'invoice%20id=999',
        'unmatched bracket in invoice_id' => 'invoice[id=999',
        'leading space in invoice_id' => '%20invoice_id=999',
        'NUL cuts the name' => 'invoice_id%00ignored=999',
        'array form of success' => 'success[]=1',
        'keyed array form of state' => 'state[x]=Zz09',
        'nested brackets on invoice_id' => 'invoice_id[a][b=999',
        'dot in signature_v2' => 'signature.v2=abc',
        'dot in auth_code' => 'auth.code=zzz',
        'dot in card_token' => 'card.token=tok',
    ]);

    it('keeps accepting a name PHP does not register as a signed field', function (string $extra): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];

        expect(returnLinks()->isValid($paid . '&' . $extra, ['context' => 'redirect']))->toBeTrue();
    })->with(['utm.source=mail', 'a+b=1', 'invoice_id2=1', 'filter[a]=1', 'invoice_ids=1']);

    it('refuses the same names when the link is only a query string', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];
        $query = (string) parse_url($paid, PHP_URL_QUERY);

        expect(returnLinks()->isValid($query . '&invoice.status=FAILED', ['context' => 'redirect']))->toBeFalse();
    });
});

/**
 * PHP drops a query name nested deeper than `max_input_nesting_level` and, with
 * it, deletes any value already registered under the part before its first `[`.
 * A framework's error handler turns the warning PHP emits for that into an
 * exception, unless `error_reporting()` excludes it, as it does under `@`. The
 * handler below ignores what `error_reporting()` excludes, the way Laravel's
 * does, and `display_errors` is off so that a warning that slips through is
 * not printed instead of raised.
 */
describe('names nested deeper than PHP allows', function (): void {
    beforeEach(function (): void {
        $this->displayErrors = ini_get('display_errors');
        ini_set('display_errors', '0');
        set_error_handler(static function (int $level, string $message): bool {
            if (! (error_reporting() & $level)) {
                return false;
            }

            throw new ErrorException($message, 0, $level);
        });
    });

    afterEach(function (): void {
        restore_error_handler();
        ini_set('display_errors', $this->displayErrors);
    });

    it('refuses a too-deep name whose base is a signed or read parameter, without a warning', function (string $base): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];
        $deep = $base . str_repeat('[a]', 65) . '=x';

        expect(returnLinks()->isValid($paid . '&' . $deep, ['context' => 'redirect']))->toBeFalse()
            ->and(fn () => returnLinks()->verify($paid . '&' . $deep, ['context' => 'redirect']))->toThrow(PaylinkSignatureException::class);
    })->with(['invoice_id', 'external_reference', 'state', 'invoice.status', 'invoice+status', '%20success']);

    it('refuses a name at the nesting limit whose base is a signed parameter', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];

        expect(returnLinks()->isValid($paid . '&invoice_id' . str_repeat('[a]', 64) . '=x', ['context' => 'redirect']))->toBeFalse();
    });

    it('refuses a NUL placed between the first bracket and many more', function (string $name, string $value): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];
        $link = $paid . '&' . $name . "\0" . str_repeat('[', 64) . '=' . $value;

        expect(returnLinks()->isValid(str_replace("\0", '%00', $link), ['context' => 'redirect']))->toBeFalse()
            ->and(fn () => returnLinks()->verify(str_replace("\0", '%00', $link), ['context' => 'redirect']))->toThrow(PaylinkSignatureException::class);
    })->with([
        'invoice_status' => ['invoice%5Bstatus', 'FAILED'],
        'invoice_id' => ['invoice%5Bid', '999'],
        'external_reference' => ['external%5Breference', 'other'],
    ]);

    it('keeps accepting a too-deep name under an unrelated base', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];

        expect(returnLinks()->isValid($paid . '&filter' . str_repeat('[a]', 65) . '=x', ['context' => 'redirect']))->toBeTrue();
    });

    it('answers for a query string alone', function (): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(returnLinks()->isValid($query . '&message' . str_repeat('[a]', 100) . '=x', ['context' => 'redirect']))->toBeFalse();
    });
});

/**
 * PHP splits a query string on every character of `arg_separator.input`, so a
 * server configured with `&;` reads `a=1;external_reference=X` as two
 * parameters. The setting cannot change at runtime, so the check runs in a
 * subprocess started with it.
 */
describe('query strings split on every configured separator', function (): void {
    function validInSubprocess(string $link, string $separators, string $maxInputVars = '1000'): string
    {
        $command = escapeshellarg(PHP_BINARY)
            . ' -d ' . escapeshellarg('arg_separator.input=' . $separators)
            . ' -d ' . escapeshellarg('max_input_vars=' . $maxInputVars)
            . ' ' . escapeshellarg(__DIR__ . '/Support/return-link-valid.php')
            . ' ' . escapeshellarg($link);

        return trim((string) shell_exec($command));
    }

    it('refuses a repeated signed parameter joined with a configured separator', function (): void {
        $paid = goldenLink('redirect, paid, with an external_reference')['url'];

        expect(validInSubprocess($paid, '&'))->toBe('1')
            ->and(validInSubprocess($paid, '&;'))->toBe('1')
            ->and(validInSubprocess($paid . '&a=1;external_reference=X', '&'))->toBe('1')
            ->and(validInSubprocess($paid . '&a=1;external_reference=X', '&;'))->toBe('0')
            ->and(validInSubprocess($paid . ';external_reference=X', '&;'))->toBe('0');
    });
});

/**
 * Laravel's default middleware leaves the query array `TrimStrings` and
 * `ConvertEmptyStringsToNull` shaped: every string value is trimmed and an empty
 * one becomes `null`. GetPayIn signs an empty `message` as an empty string and
 * sends it as `message=`, and no value it sends has white space at either end.
 */
describe('arrays shaped by Laravel middleware', function (): void {
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    function afterMiddleware(array $query): array
    {
        return array_map(static function (mixed $value): mixed {
            $trimmed = is_string($value) ? trim($value) : $value;

            return $trimmed === '' ? null : $trimmed;
        }, $query);
    }

    /**
     * @return array<string, string>
     */
    function emptyMessageQuery(): array
    {
        $fields = ['success' => '0', 'invoice_id' => '7', 'invoice_status' => 'UNPAID', 'message' => ''];

        return $fields + [
            'signature' => Signature::build(['0', '7', 'UNPAID', ''], 'test_hash_token_abc123'),
            'signature_v2' => Signature::buildV2(SignatureContext::Redirect, $fields, 'test_hash_token_abc123'),
        ];
    }

    it('verifies every link GetPayIn built', function (array $case): void {
        parse_str((string) parse_url($case['url'], PHP_URL_QUERY), $query);

        $link = returnLinks()->verify(afterMiddleware($query), ['context' => $case['context']]);

        expect($link->signatureVersion)->toBe(2)
            ->and($link->message)->toBe($case['fields']['message'] ?? '')
            ->and($link->externalReference)->toBe(isset($case['fields']['external_reference']) ? (string) $case['fields']['external_reference'] : null)
            ->and($link->state)->toBe($case['unsigned']['state'] ?? null);
    })->with(goldenLinkCases());

    it('reads a null message as the empty one GetPayIn signed', function (): void {
        $query = afterMiddleware(emptyMessageQuery());

        expect($query['message'])->toBeNull();

        $link = returnLinks()->verify($query, ['context' => 'redirect']);

        expect($link->signatureVersion)->toBe(2)
            ->and($link->message)->toBe('')
            ->and($link->raw['message'])->toBe('');
    });

    it('reads a null message as the empty one under version 1', function (): void {
        $query = afterMiddleware(emptyMessageQuery());
        unset($query['signature_v2']);

        $link = returnLinks()->verify($query, ['context' => 'redirect', 'requireSignatureV2' => false]);

        expect($link->signatureVersion)->toBe(1)
            ->and($link->unverifiedMessage)->toBe('')
            ->and($link->raw['message'])->toBe('');
    });

    it('refuses a null signed parameter that GetPayIn would have sent with a value', function (string $name): void {
        $query = afterMiddleware(emptyMessageQuery());
        $query[$name] = null;

        expect(returnLinks()->isValid($query, ['context' => 'redirect']))->toBeFalse();
    })->with(['success', 'invoice_id', 'invoice_status', 'external_reference']);

    it('refuses a null state when one is expected', function (): void {
        $query = afterMiddleware(emptyMessageQuery() + ['state' => '']);

        expect(returnLinks()->isValid($query, ['context' => 'redirect', 'expectedState' => 'S1']))->toBeFalse();
    });
});

/**
 * PHP reads the text before a link's first `?` as parameters too when it holds
 * `=` or a separator, so a pair hidden there is read by the application and
 * never seen by a check that starts at the `?`.
 */
describe('text before the first question mark', function (): void {
    it('refuses a link whose text before its first ? PHP would read as parameters', function (string $prefix): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $options = ['context' => 'redirect'];

        expect(returnLinks()->isValid('https://shop.example/return?' . $query, $options))->toBeTrue()
            ->and(returnLinks()->isValid($prefix . '?' . $query, $options))->toBeFalse();
    })->with([
        'a pair' => 'invoice_status=PAID',
        'a pair and an open value' => 'invoice_status=PAID&z=',
        'a bare value' => 'z=',
        'a separator' => 'a&b',
    ]);

    it('refuses a separator configured for PHP before the first ?', function (): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(validInSubprocess('https://shop.example/return?' . $query, '&;'))->toBe('1')
            ->and(validInSubprocess('a;b?' . $query, '&;'))->toBe('0')
            ->and(validInSubprocess('https://shop.example/a;b?' . $query, '&'))->toBe('1');
    });

    it('under a configured ; reads an address with a plain ; as a path and refuses one that sets success', function (): void {
        $query = (string) parse_url(goldenLink('redirect, declined')['url'], PHP_URL_QUERY);

        expect(validInSubprocess('https://shop.example/a;b?' . $query, '&;'))->toBe('1')
            ->and(validInSubprocess('/a;success=1;z=?' . $query, '&;'))->toBe('0');
    });

    it('refuses text before the first ? that is not an address', function (string $prefix): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $options = ['context' => 'redirect'];

        expect(returnLinks()->isValid($prefix . '?' . $query, $options))->toBeFalse();
    })->with([
        'a word' => 'junk',
        'a relative path' => 'return/page',
        'a scheme without slashes' => 'https:shop.example',
        'a leading space' => ' https://shop.example/r',
    ]);

    it('accepts an absolute address or a path before the first ?', function (string $prefix): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(returnLinks()->isValid($prefix . '?' . $query, ['context' => 'redirect']))->toBeTrue();
    })->with([
        'https' => 'https://shop.example/return',
        'an app scheme' => 'myapp://return',
        'a path' => '/return',
    ]);

    it('accepts an address whose path holds = or a separator, because PHP reads only the query as parameters', function (string $address): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $options = ['context' => 'redirect'];

        expect(returnLinks()->isValid($address . '?' . $query, $options))->toBeTrue()
            ->and(returnLinks()->verify($address . '?' . $query, $options)->invoiceId)->toBe(returnLinks()->verify('https://shop.example/r?' . $query, $options)->invoiceId);
    })->with([
        'an = in the path' => 'https://shop.example/p=1',
        'a ; in the path' => 'https://shop.example/a;b',
        'a & in the path' => 'https://shop.example/a&b',
        'an = in an app path' => 'myapp://r/p=1',
        'an = in a root path' => '/p=1',
    ]);

    it('refuses an address whose text before the first ? PHP reads as a different value for a parameter the verifier reads', function (string $prefix, string $golden): void {
        $query = (string) parse_url(goldenLink($golden)['url'], PHP_URL_QUERY);
        $link = $prefix . '?' . $query;

        expect(returnLinks()->isValid($query, ['context' => 'redirect']))->toBeTrue()
            ->and(returnLinks()->isValid($link, ['context' => 'redirect']))->toBeFalse();
    })->with([
        'a success and a status set before the ?' => ['/&success=1&invoice_status=PAID&x=', 'redirect, declined'],
        'an external reference set before the ?' => ['/&external_reference=ORDER-9&z=', 'redirect, authorization held'],
        'a success swallowed into a value' => ['/&success=', 'redirect, declined'],
        'a scheme address with a pair' => ['x://&success=', 'redirect, declined'],
    ]);

    it('names the parameter PHP reads differently', function (): void {
        $query = (string) parse_url(goldenLink('redirect, authorization held')['url'], PHP_URL_QUERY);

        expect(fn () => returnLinks()->verify('/&external_reference=ORDER-9&z=?' . $query, ['context' => 'redirect']))
            ->toThrow(PaylinkSignatureException::class, '"external_reference"');
    });

    it('still refuses an = or a separator before the first ? when the text is not an address', function (string $prefix): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(returnLinks()->isValid($prefix . '?' . $query, ['context' => 'redirect']))->toBeFalse();
    })->with([
        'a pair' => 'p=1',
        'a pair after a path' => 'r/p=1',
        'a separator' => 'a;b',
    ]);

    it('accepts a single leading ? with nothing before it, the form of location.search', function (): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $options = ['context' => 'redirect'];

        expect(returnLinks()->isValid('?' . $query, $options))->toBeTrue()
            ->and(returnLinks()->verify('?' . $query, $options)->invoiceId)->toBe(returnLinks()->verify($query, $options)->invoiceId);
    });

    it('still refuses a leading ? that is doubled or holds a second ?', function (string $prefix, string $suffix): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(returnLinks()->isValid($prefix . $query . $suffix, ['context' => 'redirect']))->toBeFalse();
    })->with([
        'two leading marks' => ['??', ''],
        'a mark inside the query' => ['?', '&z=a?b'],
        'a fragment' => ['?', '#f'],
    ]);

    it('refuses a raw ? after the first one', function (): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(returnLinks()->isValid('https://shop.example/r?' . $query . '&z=a?b', ['context' => 'redirect']))->toBeFalse();
    });
});

/**
 * GetPayIn percent-encodes every value it puts on a link, so a raw `#` is
 * never part of a genuine query. It could only start a fragment, which a
 * `redirectionUrl` must not carry.
 */
describe('a # in a string link', function (): void {
    it('refuses a link that contains a #, wherever it sits', function (string $suffix): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $options = ['context' => 'redirect'];

        expect(returnLinks()->isValid('https://shop.example/return?' . $query, $options))->toBeTrue()
            ->and(returnLinks()->isValid('https://shop.example/return?' . $query . $suffix, $options))->toBeFalse()
            ->and(returnLinks()->isValid($query . $suffix, $options))->toBeFalse();
    })->with([
        'an empty fragment' => '#',
        'a fragment' => '#top',
        'a fragment that looks like a query' => '#&success=1',
        'a fragment that looks like a pair' => '#success=1',
    ]);

    it('refuses a link whose # comes before the ?', function (): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(returnLinks()->isValid('https://shop.example/return#x?' . $query, ['context' => 'redirect']))->toBeFalse();
    });

    it('accepts a value that carries an encoded #', function (): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);

        expect(returnLinks()->isValid($query . '&note=a%23b', ['context' => 'redirect']))->toBeTrue();
    });
});

/**
 * PHP stops registering parameters after `max_input_vars`, so a signed or read
 * parameter that comes after that many others never reaches the application,
 * while the link still carries it. The setting cannot change at runtime, so the
 * check runs in a subprocess started with it.
 */
describe('queries longer than max_input_vars', function (): void {
    it('refuses a link whose read parameters PHP dropped', function (): void {
        $paid = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $padding = implode('&', array_map(static fn (int $i): string => "p{$i}=1", range(1, 10)));

        expect(validInSubprocess($padding . '&' . $paid, '&', '1000'))->toBe('1')
            ->and(validInSubprocess($padding . '&' . $paid, '&', '5'))->toBe('0')
            ->and(validInSubprocess($paid . '&' . $padding, '&', '100'))->toBe('1');
    });
});

/**
 * A framework may hand over its query with the pairs sorted by name, which is
 * not the order PHP registered them in. The verdict must not depend on where a
 * pair sits, so each case is judged with the extra pair before, after and
 * sorted into the genuine ones. The error handler honors `error_reporting()`,
 * as a framework's does.
 */
describe('pairs in any order', function (): void {
    beforeEach(function (): void {
        $this->displayErrors = ini_get('display_errors');
        ini_set('display_errors', '0');
        set_error_handler(static function (int $level, string $message): bool {
            if (! (error_reporting() & $level)) {
                return false;
            }

            throw new ErrorException($message, 0, $level);
        });
    });

    afterEach(function (): void {
        restore_error_handler();
        ini_set('display_errors', $this->displayErrors);
    });

    function sortedQuery(string $query): string
    {
        $parts = explode('&', $query);
        usort($parts, static fn (string $a, string $b): int => strcmp(urldecode(explode('=', $a, 2)[0]), urldecode(explode('=', $b, 2)[0])));

        return implode('&', $parts);
    }

    it('refuses a renamed or cut name in every order', function (string $extra): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $options = ['context' => 'redirect'];

        expect(returnLinks()->isValid($query, $options))->toBeTrue();

        foreach ([$query . '&' . $extra, $extra . '&' . $query, sortedQuery($query . '&' . $extra)] as $link) {
            expect(returnLinks()->isValid($link, $options))->toBeFalse()
                ->and(returnLinks()->isValid('https://shop.example/return?' . $link, $options))->toBeFalse();
        }
    })->with([
        'external.reference' => 'external.reference=r1',
        'invoice.status' => 'invoice.status=FAILED',
        'invoice.id' => 'invoice.id=2',
        'invoice+status' => 'invoice+status=FAILED',
        'invoice[id' => 'invoice[id=2',
        'NUL cut' => 'invoice_id%00ignored=2',
        'NUL with brackets' => 'invoice%5Bid%00' . '[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[=2',
        'deep nesting' => 'invoice_id' . '[a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a][a]' . '=x',
    ]);

    it('keeps accepting genuine links with merchant parameters in any order', function (string $extra): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $options = ['context' => 'redirect'];

        foreach ([$query . '&' . $extra, $extra . '&' . $query, sortedQuery($query . '&' . $extra)] as $link) {
            expect(returnLinks()->isValid($link, $options))->toBeTrue()
                ->and(returnLinks()->isValid('https://shop.example/return?' . $link, $options))->toBeTrue();
        }
    })->with(['order=5', 'utm.source=mail', 'filter[x]=1', 'a+b=1']);

    it('refuses more pairs than max_input_vars whatever their order', function (): void {
        $query = (string) parse_url(goldenLink('redirect, paid, with an external_reference')['url'], PHP_URL_QUERY);
        $padding = implode('&', array_map(static fn (int $i): string => "p{$i}=1", range(1, 10)));

        expect(validInSubprocess($padding . '&' . $query, '&', '5'))->toBe('0')
            ->and(validInSubprocess($query . '&' . $padding, '&', '5'))->toBe('0')
            ->and(validInSubprocess(sortedQuery($query . '&' . $padding), '&', '5'))->toBe('0')
            ->and(validInSubprocess(sortedQuery($query . '&' . $padding), '&', '1000'))->toBe('1');
    });
});
