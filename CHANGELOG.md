# Changelog

All notable changes to this package are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres
to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.4.0] - 2026-12-25

### Breaking

- `cards->tokenize` is removed. It posted a card number to `tokens/card`, an endpoint that no longer exists, so every call failed. Use `cards->createTokenization`, which opens a hosted tokenization: the payer enters the card on the hosted page, so no card data reaches your server.
- `WebhookEvent::$event` is `null` when only the version 1 signature vouched for the payload, because version 1 does not cover the event name. The name the payload claims is on `unverifiedEvent`, and `type()` returns `null` then. At version 1 only `success`, `invoiceId` and `invoiceStatus` are exposed as verified: `message` is `null` on `WebhookEvent` and `VerifiedReturnLink` and the text the payload claims is on `unverifiedMessage`; the rest stay on `raw`. Read `signatureVersion` to tell the two apart.
- A charge the issuer holds for the payer to authenticate (HTTP 202) used to be thrown as a `PaylinkApiException`. `cards->charge` now returns it with `requiresAuthentication` true, and every other charge result carries `requiresAuthentication` false. Code that reads `invoiceNumber` straight off the result must check the flag first, and code that built the result array by hand needs the new key.
- The new exception classes change what a 404, a 409 and a 422 under `idempotency_key` throw: `PaylinkNotFoundException`, `PaylinkConflictException` and `PaylinkIdempotencyKeyException` instead of a bare `PaylinkApiException`. Code that compares `$error::class` must change; `catch (PaylinkApiException)` and `instanceof PaylinkApiException` still hold.
- The 422 with the message "This charge was already submitted with the same idempotency key." and no field errors is now thrown as `PaylinkChargeAlreadySubmittedException`, and a `vcc->charge` 422 with `unconfirmed: true` as `PaylinkChargeUnconfirmedException`. Both are still `PaylinkApiException`s.
- An idempotency key with a space at either end, a tab or other control character, a non-ASCII character, or more than 64 characters is now refused with `PaylinkValidationException` before anything is sent. Version 0.3 sent any non-empty key.
- The message of a 422 about the idempotency key is now the field error GetPayIn gives for `idempotency_key`, not the general message.
- `payments->settle`, `payments->void`, `payments->reverseAuthorization`, `payments->checkStatus` and `cards->revoke` no longer take an `$idempotencyKey`: the API ignores it on those calls. A call that names the argument must drop it.
- `invoices->create`, `cards->charge` and `vcc->charge` now throw `PaylinkValidationException` before sending when a field GetPayIn requires is missing (the payer fields without `customerId`, the order or price fields without `items`) or one it refuses is present with `items`. They used to send the call and fail with a 422.
- A United States or Canadian billing address missing its state or postal code now throws `PaylinkValidationException` naming the field, instead of being sent without it.
- `payments->refund` returns `refundAmount` as a string in major units, exactly as GetPayIn sends it (`"10.5"`), or `null`. It used to be an integer cast, which cut `10.50` to `10`. Code that did arithmetic on it must convert the string.
- `LaravelHttpTransport` throws `PaylinkConnectionException` when the request fails to connect, times out or loses the connection, where it used to let Laravel's exceptions through: version 0.3 called `send()` with no catch at all, so `ConnectionException`, Guzzle's `RequestException` (Laravel 12.24 and older) and Illuminate's `RequestException` (Laravel 12.25 and newer) all escaped. Code that catches any of them around an SDK call must change: a connection failure is now a `PaylinkConnectionException`, with the original exception on `getPrevious()`, and a complete HTTP 4xx or 5xx response is now a `PaylinkApiException` or one of its subclasses, as with the cURL transport: on Laravel 12.25 and newer the response of Illuminate's `RequestException`, on Laravel 12.24 and older the response of Guzzle's `ClientException` or `ServerException`. Any other Guzzle `RequestException`, an Illuminate `RequestException` whose transfer reported an error such as a body cut off mid-transfer, and a cut-off 2xx are a `PaylinkConnectionException`. Calls that are safe to replay are now retried after a connection failure.
- `VerifiedReturnLink::$authCode` and `$cardToken` are renamed `$unverifiedAuthCode` and `$unverifiedCardToken`, because neither is covered by a signature. Code that reads the old names must use the new ones.
- `webhooks->verify` and `webhooks->isValid` require `signature_v2` by default: a payload without it throws `PaylinkSignatureException` (`isValid` returns `false`). Pass `requireSignatureV2: false` to accept a version 1 signature.
- `webhooks->verify` and `webhooks->isValid` throw `PaylinkValidationException` when you pass an empty `hashToken`, instead of verifying against an empty key.

### Fixed

- The hash token is marked `#[\SensitiveParameter]` wherever the SDK takes it, so it does not appear in the stack trace of an exception.
- The message of a `PaylinkConnectionException` names the scheme, host and path of the request, not its query string.
- `LaravelHttpTransport` does not follow redirects: a 3xx answer is returned as it is.
- A webhook payload value that cannot be turned into text for signing, such as a non-finite number, makes `webhooks->verify` throw `PaylinkSignatureException` and `webhooks->isValid` return `false`.
- A body cut off mid-transfer, or a timeout, is a `PaylinkConnectionException`. On a call the SDK never retries (`settle`, `void`, `reverseAuthorization`, the 3-D Secure `completeAuthentication`, or a charge or refund sent without an idempotency key), that means the outcome is unknown: the request may have reached GetPayIn, so check the payment before you repeat the call.
- `payments->settle`, `payments->void` and `payments->reverseAuthorization` are never retried. The API does not read an `Idempotency-Key` on them, so a replay after a lost answer could act twice. A key counts as retry-safe only on `invoices->create`, `vcc->charge`, `cards->charge`, `payments->refund`, `recurring->create`, `products->create` and `customers->create`, the calls that honor it. If the answer to a settle is lost, call `payments->checkStatus` before you capture again.
- Webhook verification now checks `signature_v2` whenever a delivery carries it. It signs each field by name, the event name and the kind of message: the event name is now authenticated, and a payload whose `signature_v2` does not verify is refused. A payload with `signature_v2` that does not verify is never retried against the version 1 signature.
- The version 1 webhook check now holds `success`, `invoice_id`, `invoice_status` and `message` to the shapes GetPayIn really sends.
- A webhook for an invoice created with an `externalReference` signs `external_reference` after `message` on version 1 even when it carries no subscription or card block. Verification of such a webhook used to fail.
- Text values are trimmed before they are signed and sent, the way GetPayIn trims them (white space and invisible characters such as a no-break space, zero-width space, byte order mark and the left-to-right and right-to-left marks), except `returnState`. A value with such a character at either end used to fail verification.
- A billing `country` is matched without regard to case, and the upper-cased value is what gets signed and sent. `us` satisfied neither this SDK's check nor GetPayIn's, so the state and postal code were quietly dropped.
- `cards->charge` throws `PaylinkChargeUnconfirmedException` with the status GetPayIn sent when a 2xx answer is not a usable charge result: `success` is not `true`, `data` is empty, a list or lacks a field of a charge answer, or a request to authenticate comes without its step-up details. Any 202 that is not a request to authenticate is refused too, even one that carries the fields of a paid charge, because a completed charge is only ever a 201. It used to return a charge with zero values or throw a plain `PaylinkApiException`.
- A 2xx answer that says `success` false to `cards->charge`, `cards->completeAuthentication`, `vcc->charge`, `payments->settle`, `void`, `reverseAuthorization` or `refund` is now thrown as that call's unknown-outcome exception (`PaylinkChargeUnconfirmedException` for a charge, `PaylinkOutcomeUnknownException` for the others) with the status GetPayIn sent, not as a plain `PaylinkApiException` that reads like a decline. The 202 that asks for authentication on `cards->charge` is still a result, but a step is now refused unless it is a 202 with `success` false: a step on a 200 or 201, or with `success` true or missing, now throws. Answers outside 2xx are unchanged.
- `cards->charge`, `cards->completeAuthentication`, `vcc->charge`, `payments->settle`, `void`, `reverseAuthorization` and `refund` throw the same exception, with the status GetPayIn sent, when a 2xx answer's `data` lacks (or holds `null` for) a field GetPayIn always sends, instead of returning `0` or an empty string. For the charges that is `invoice_id`, `invoice_number`, `amount`, `currency` and `paid_status`, plus `card_token` on `cards->charge` and `completeAuthentication`; for the others it is `invoice_id` and `paid_status`. On `cards->charge` a value that is a list or an object counts as missing too, and so does a request to authenticate whose `data` lacks or holds a non-value for `invoice_id`, `card_token`, `step_up_url`, `access_token` or `authentication_transaction_id`. `auth_code` and `refund_amount` stay optional.
- Documented that the `amount` in the answer of `cards->charge`, `cards->completeAuthentication` and `vcc->charge` is the invoice total in hundredths of the currency's major unit (the `price` you send times 100, or the total of the `items`), for every currency. On `cards->charge` it includes any fees your account passes on to the customer.
- `cards->completeAuthentication` and `vcc->charge` throw `PaylinkChargeUnconfirmedException` when a 2xx answer's `success` is not `true`, and `cards->charge`, `completeAuthentication` and `vcc->charge` throw it when `amount` or `invoice_id` is not a whole number (for example `"abc"`), instead of returning `0`.
- Documented that product `price` and the prices of `items` are in hundredths of the major unit, for every currency.
- A blank idempotency key is no longer treated as a key: it is not sent and does not make a request retryable.
- The README text on idempotency now describes what GetPayIn does: a payment with a reused key returns the first payment or is refused with 422 depending on the integration, a refund or recurring request is refused with 409.

### Added

- `PaylinkOutcomeUnknownException`, a `PaylinkApiException` for an answer that does not say whether a call took effect. `payments->settle`, `payments->void`, `payments->reverseAuthorization` and `payments->refund` throw it, with the status GetPayIn sent, when a 2xx answer has a body that is not a JSON object with a `data` object, says `success` false, or has a `data` object without `invoice_id` or `paid_status`; they used to throw a plain `PaylinkException` with no status, or read missing fields as zeros. Check the payment with `payments->checkStatus` or the webhook before you repeat the call. It is never retried. It is the parent of `PaylinkChargeUnconfirmedException` and `PaylinkChargeAlreadySubmittedException`, so one `catch` covers all three. One `catch` of `PaylinkOutcomeUnknownException` covers the answers that arrive and do not say whether the call took effect, but not every case where the outcome is unknown: a connection error (a timeout or a body cut off) on a write that was not retried, and a 5xx on a call that was sent once (`settle`, `void`, `reverseAuthorization`, `cards->completeAuthentication`, or a `cards->charge`, `vcc->charge` or `payments->refund` without a key), may also have been applied. After any of those on a write, call `payments->checkStatus` or wait for the webhook before you send it again, unless you resend a keyed call with the same key. A read (`checkStatus`, a list or a get) whose 2xx answer has no `data` object throws a plain `PaylinkApiException` with the status GetPayIn sent.
- `PaylinkChargeAlreadySubmittedException`, a `PaylinkOutcomeUnknownException` for the 422 "This charge was already submitted with the same idempotency key." that a `cards->charge` or `vcc->charge` gets when it is sent again after a timeout, and that a `vcc->charge` with no key gets when it repeats the same card, amount, currency and purpose, because GetPayIn treats those repeats as the same charge. It is not a decline: the first attempt was recorded and its outcome is unknown, so check your records or the webhook before you charge again. It is never retried.
- `PaylinkChargeUnconfirmedException`, a `PaylinkOutcomeUnknownException` for the 422 a `vcc->charge` gets with `unconfirmed: true` (`charge_unconfirmed`): the bank never answered, or an earlier attempt for the same card and amount is still unanswered, so the card may already be charged. It is not a decline, so check your records or the webhook before you charge again. It is never retried. It is also thrown, with the status GetPayIn sent, when a 2xx answer to `cards->charge`, `cards->completeAuthentication` or `vcc->charge` has a body that is not a JSON object with a `data` object (a page from a proxy, `{}`, a list, no `data`), says `success` false, or (on `cards->completeAuthentication` and `vcc->charge`) lacks a field GetPayIn always sends, and when `cards->charge` is answered 202 with neither a result nor a request to authenticate: the outcome is unknown and the charge may have gone through. A charge that waits for the payer (202 `requires_authentication`) is still a result.
- `signature_v2` on every signed request, next to the version 1 `signature`, bound to the endpoint it is for. An integration that requires version 2 now works with the SDK.
- Version 2 webhook checks: a webhook is refused when it carries a field outside GetPayIn's unsigned list, when a field name is not lowercase letters, digits and underscores, or when `event`, `success`, `invoice_id`, `invoice_status` or `message` is missing.
- `returnLinks->verify` and `returnLinks->isValid` for the browser redirect and the mobile app return link: both signatures, `external_reference` verified, `state` returned unsigned for your own check, and an optional `expectedState` check. A link without `signature_v2` is refused by default, because version 2 is the stronger check; pass `requireSignatureV2` false to accept a version 1 link. A link is refused when `success`, `invoice_id` or `invoice_status` is missing, when an array link carries a `state`, or any other parameter the verifier reads, that is not a string or a number (a framework may parse a repeated name into a list), and when the `expectedState` key is present but its value is `null` or empty; leave the key out to skip the check. An option the verifier does not know is refused.
- `returnLinks->verify` and `returnLinks->isValid` refuse a link that carries a parameter name PHP would read as one of the parameters the verifier reads or signs (for example `invoice.status` or `invoice[id`), so the value that was verified is the value your application reads.
- `returnLinks->verify` and `returnLinks->isValid` refuse a link given as a string when it contains a `#`, when its query contains a second `?`, or when the text before its first `?` is not an address. A string must start with `scheme://` or `/`, or be a bare query, which may begin with a single `?` (the form of `location.search`); an address may hold `=` or a separator in its path, but a return link whose text before the `?` PHP would read differently is refused. GetPayIn percent-encodes every value, so none of these appears in a genuine link, and the query of your own return address must percent-encode any `?` and `#` it holds. A raw `;` is part of a value and is accepted when `arg_separator.input` is the default `&`; it splits the query only when that setting contains `;`, and then the link is refused if the split changes a parameter the verifier reads. Percent-encode it either way. Each parameter the verifier reads is also checked on its own: the name must be spelled exactly, appear as a single value and be read the same way by PHP, so the value that was verified is the value your application reads.
- `cards->createTokenization` for hosted tokenization. The currency is sent upper-cased.
- `externalReference` and `returnState` on `invoices->create`. Neither is part of the signature.
- `refundAmount`, `refundCurrency` and `signatureVersion` on `WebhookEvent`. The refund fields and `authCode` are delivered outside the signatures; read them as information.
- `requireSignatureV2` on `webhooks->verify`, and `returnLinks` on `PaylinkClient` and the Laravel facade.
- `PaylinkNotFoundException` (404), `PaylinkConflictException` (409) and `PaylinkIdempotencyKeyException` (422 under `idempotency_key`), all still `PaylinkApiException`, with GetPayIn's message. `isNotFound()` and `isIdempotencyKeyRejected()` on `PaylinkApiException`.
- `PaylinkValidationException`, thrown before a request leaves the SDK when the parameters cannot make a valid call. It carries `field`, the SDK name of the offending input.
- `products` and `customers`: `list`, `create`, `retrieve`, `update`, `delete`, and the statistics calls `stats`, `retrieveStats` and `top`, with money per currency in minor units and the series. They are signed with version 2 only. GET and DELETE carry the token and signature in the query string, percent-encoded; POST and PATCH carry them in the JSON body. `price` is an integer in minor units, `images` sign one line per URL by position and an empty list signs as an empty line. 404 throws `PaylinkNotFoundException`, a delete of a record in use throws `PaylinkConflictException`, and a rejected field is a 422 `PaylinkApiException`. A blank id is refused before it can address the whole collection.
- `products->create` and `customers->create` accept an idempotency key. When you pass none, the SDK makes one for the call and sends the same key on every retry after a timeout or a 5xx, so a create is retried without making a second record. A reused key with a different request throws `PaylinkIdempotencyKeyException`.
- `customerId` on `invoices->create`: `firstName`, `lastName` and `email` become optional, and stay required without it. A blank value is not sent and not signed. In version 1 it signs last, after `orderDetails`.
- `items` (1 to 50 saved products, each with a whole `quantity` from 1 to 10000) on `invoices->create`, `cards->charge` and `vcc->charge`. They replace `orderTitle`, `orderAmount` and `currency` (or `price`, `product` and `currency`, or `price` and `product`), and sign after every other field in both signature versions, one product id and one quantity per entry.
- `mode`, `tokenize`, `tokenizationConsentText`, `installmentsEnabled` and `installments` on `invoices->create` (unsigned), checked against GetPayIn's rules, and `externalReference`, `tokenizationId` and `fields` on the result.
- `cards->charge` signs and sends `cvv`, `customerIp`, `userAgent`, `deviceFingerprintId`, `authenticationReturnUrl`, `authenticationChallenge` and `authenticationReferenceId`, in GetPayIn's order. The cardholder name and the billing address are optional.
- `cards->setupAuthentication` and `cards->completeAuthentication`, the first and last steps of a 3-D Secure charge, and the `requiresAuthentication` result of a charge that waits for the payer (HTTP 202), which is returned and no longer thrown.
- `recurring->payEarly($mandateId, $intent)` opens a checkout for the next installment or for everything still due. Only the mandate id is signed.

## [0.3.0] - 2026-11-18

### Fixed

- `webhooks->verify()` now accepts `card_token.created` and `card_token.failed`. Both carry the
  tokenisation and the card it produced, and GetPayIn signs all of those fields; this SDK signed
  none of them, so every card-token webhook failed verification. Both events are on by default for
  every integration, so any integrator saving cards was receiving webhooks it could not verify.

### Added

- `CardTokenCreated` and `CardTokenFailed` on `WebhookEventType`.
- The saved card on `WebhookEvent`: `tokenizationId`, `cardToken`, `cardBrand`, `cardLast4`,
  `cardExpMonth` and `cardExpYear`. They are appended after `raw`, so positional construction of an
  event written before they existed still works.

## [0.2.0] - 2026-08-06

### Added

- Optional `iframe` param on `invoices->create` — pass `'iframe' => true` to enable
  embedded (iframe) checkout. Like `payment_mode`, it is sent in the request body but
  excluded from the HMAC signature.

## [0.1.0] - 2026-08-04

### Added

- Initial GetPayIn PHP SDK: `invoices`, `payments`, `vcc`, `cards`, and `recurring`
  resources, plus `webhooks` signature verification.
- Framework-agnostic HTTP layer with a pluggable `Transport` (cURL by default) and
  an optional `LaravelHttpTransport` adapter for the `Http` facade.
- Byte-exact request signing verified against the shared golden-signature vectors.
- Transient-failure retries with exponential backoff, jitter, `Retry-After`, and
  replay-safety (never retries a bare charge).
- PSR-3 logging with secret masking, and optional auto-discovered Laravel
  integration (service provider, `Paylink` facade, publishable config).

[0.2.0]: https://github.com/GetPayin-Tech/paylink-php/releases/tag/v0.2.0
[0.1.0]: https://github.com/GetPayin-Tech/paylink-php/releases/tag/v0.1.0
