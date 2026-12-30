# @getpayin/paylink

[![CI](https://github.com/GetPayin-Tech/paylink-php/actions/workflows/ci.yml/badge.svg)](https://github.com/GetPayin-Tech/paylink-php/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/getpayin/paylink.svg)](https://packagist.org/packages/getpayin/paylink)
[![PHP](https://img.shields.io/packagist/php-v/getpayin/paylink.svg)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Official server-side PHP SDK for the GetPayIn payment integration API: hosted checkouts, payment operations, card tokens, recurring mandates, saved products and customers, and webhook and return link verification.

The SDK signs every request exactly the way GetPayIn expects, so you never reproduce the HMAC signing rules yourself. It is **framework-agnostic** (plain PHP, Symfony, Laravel, a queue worker) with **no required Composer dependencies** beyond `ext-curl`, `ext-json`, and PSR-3.

## Requirements

- PHP 8.2+
- `ext-curl`, `ext-json`

## Installation

```bash
composer require getpayin/paylink
```

## Quick start

```php
use GetPayin\Paylink\Core\PaylinkClient;

$paylink = new PaylinkClient(
    publicToken: getenv('PAYLINK_PUBLIC_TOKEN'),
    hashToken: getenv('PAYLINK_HASH_TOKEN'), // secret — server-side only
);

$checkout = $paylink->invoices->create([
    'firstName'   => 'John',
    'lastName'    => 'Doe',
    'email'       => 'john@example.com',
    'orderTitle'  => 'Gold Plan',
    'orderAmount' => '250.00',   // pass money as strings for an exact wire form
    'currency'    => 'USD',
]);
// ['checkoutUrl' => ..., 'invoiceId' => ..., 'expiresAt' => ...]

// Redirect the payer to the returned checkout URL.
header('Location: '.$checkout['checkoutUrl']);
```

Pass `'iframe' => true` to enable embedded (iframe) checkout instead of a full-page redirect:

```php
$checkout = $paylink->invoices->create([
    'firstName'   => 'John',
    'lastName'    => 'Doe',
    'email'       => 'john@example.com',
    'orderTitle'  => 'Gold Plan',
    'orderAmount' => '250.00',
    'currency'    => 'USD',
    'iframe'      => true,       // embed the returned checkout URL in an <iframe>
]);
```

Then embed the returned checkout URL on your page. The `<iframe>` needs `allow="payment *"` so Apple Pay and Google Pay work inside the frame, and your page must listen for the completion message — in iframe mode the checkout signals the parent via `postMessage` instead of redirecting:

```html
<iframe src="CHECKOUT_URL" allow="payment *"
        style="width:100%;min-height:640px;border:0" title="Secure checkout"></iframe>
<script>
  addEventListener('message', function (e) {
    if (e.origin !== 'https://pay.getpayin.com') return; // your API base origin
    if (!e.data || e.data.type !== 'paylink_payment') return;
    window.location.href = e.data.success ? '/thank-you' : '/checkout?failed=1';
  });
</script>
```

> The embedding page's origin must exactly match your integration's registered **Origin**, or the browser blocks framing and the message never arrives.

Request parameters are passed as `camelCase` arrays; results come back as `camelCase` arrays.

### Matching a payment to your order

Pass your own id as `externalReference` (up to 255 characters). It comes back on every webhook and return link for the payment, **inside their signatures**. Store the `invoiceId` that `invoices->create` returns with your order, and check that a webhook or return link names it before you act on it. Several payments may carry one reference; it is not a deduplication key.

Pass `returnState` (up to 128 letters, digits, `-` and `_`, and hard to guess) to get it back unchanged as `state` on the return link. It is **not signed**: it is your own check of the link, so compare it with the value you stored (`expectedState` does it for you): see [Return links](#return-links).

```php
$paylink->invoices->create([
    /* customer + order fields */
    'externalReference' => 'order-1057',
    'returnState'       => bin2hex(random_bytes(16)),
]);
```

### Charging a saved customer or saved products

Save a customer with [`customers->create`](#customers) and pass its `id` as `customerId`: `firstName`, `lastName` and `email` are then optional, and the payment is that customer's. Without a `customerId` all three are required, and the SDK throws `PaylinkValidationException` naming the one that is missing. A blank `customerId` counts as not sent.

Save products with [`products->create`](#products) and pass them as `items` instead of `orderTitle`, `orderAmount` and `currency`:

```php
$checkout = $paylink->invoices->create([
    'customerId'     => $customer['id'],
    'items'          => [
        ['productId' => $beans['id'], 'quantity' => 2],
        ['productId' => $grinder['id'], 'quantity' => 1],
    ],
    'redirectionUrl' => 'https://shop.example.com/return',
]);
```

`items` takes 1 to 50 entries, each a product `id` and a whole `quantity` from 1 to 10000. The amount is the sum of price times quantity in the products' hundredths of the major unit, never rounded, and the checkout title is built from the product names. Every product must be priced in one currency. `currency` is optional with `items`; when you send it, it must be that currency. `orderTitle` and `orderAmount` are refused with `items`. The same `items` work on `cards->charge` (in place of `price`, `product` and `currency`) and on `vcc->charge` (in place of `price` and `product`, with `currencyId` optional).

A call that does not use `customerId` or `items` sends exactly the body and version 1 signature it always sent.

`invoices->create` also takes these, none of them signed:

- `tokenize` keeps the payer's card as well as charging it (see [Keeping the card on a payment](#keeping-the-card-on-a-payment-the-payer-is-already-making)).
- `tokenizationConsentText` is required to keep the card when `mode` is `fields`: the exact wording the payer agreed to.
- `mode` is `redirect` (the default) or `fields`. With `fields` the result also carries a `fields` block for a browser integration that collects the card on your own page; `checkoutUrl` stays the fallback. That moves you from PCI SAQ A to SAQ A-EP, because your page owns the form.
- `installmentsEnabled` with `installments` (2 to 24) offers the payment in installments.

The result also carries `externalReference`, `tokenizationId` and the `fields` block when they apply.

> Using Laravel? Don't construct the client by hand — **inject** the configured `PaylinkClient` from the container instead. See [Using it inside Laravel](#using-it-inside-laravel).

## Payment operations

```php
$paylink->payments->void(['invoiceId' => 12345]);
$paylink->payments->settle(['invoiceId' => 12345, 'amount' => '50.00']);
$paylink->payments->reverseAuthorization(['invoiceId' => 12345]);

$status = $paylink->payments->checkStatus(['invoiceId' => 12345]);
// ['invoiceId' => 12345, 'paidStatus' => '...', 'authCode' => '...']

// Refunds are idempotent when you pass an idempotency key, so they are safe to retry:
$refund = $paylink->payments->refund(
    ['invoiceId' => 12345, 'amount' => '10.50'],
    idempotencyKey: 'refund-order-1234',
);
// ['invoiceId' => ..., 'paidStatus' => ..., 'authCode' => ..., 'refundAmount' => ...]
```

`settle`, `void` and `reverseAuthorization` take no idempotency key (the API does not read one there) and are never retried. If the answer to a settle is lost, call `checkStatus` before you capture again.

## Card tokenization

Cards are saved on GetPayIn's hosted page, so the card number never reaches your server. Open a tokenization, send the payer to its address, and take the card token from the `card_token.created` webhook:

```php
$tokenization = $paylink->cards->createTokenization([
    'firstName'         => 'Jane',
    'lastName'          => 'Doe',
    'email'             => 'jane@example.com',
    'externalReference' => 'customer-42-card', // your id; makes a retry safe
    'redirectionUrl'    => 'https://shop.example.com/cards/return',
    'webhookUrl'        => 'https://shop.example.com/webhooks/getpayin',
]);

// Send the payer here before $tokenization['expiresAt']:
// $tokenization['tokenizationUrl'], $tokenization['status'] ('pending')
```

On the page the card is authorized for one unit of your currency (set `currency` to change it, in any case) to prove it is live, and the hold is released straight away: the payer is not charged. Then:

- **The signed `card_token.created` webhook is the delivery to trust.** A run that cannot store the card raises `card_token.failed` instead.
- A repeated call with the same `externalReference` returns the run already opened, or the card it produced (`status` `completed`, `cardToken` set), rather than putting a second hold on the payer.
- The call is refused with `403` when card saving is not enabled for your account, and the SDK does not retry it on its own.

> **Upgrading from 0.3:** `cards->tokenize`, which sent a card number from your server, is removed. The endpoint it called no longer exists, so every call failed. Use `cards->createTokenization` as above.

Then charge the saved card, and revoke it when you are done with it:

```php
$paylink->cards->charge([
    'cardToken' => 'CRD-9a07', // from the card_token.created webhook
    'initiator' => 'merchant',
    'currency'  => 'USD',
    'price'     => '100.00',
    'product'   => 'Monthly rebill',
]);

$paylink->cards->revoke(['cardToken' => 'CRD-9a07']);
```

In a charge result, `amount` is the invoice total in hundredths of the currency's major unit (the `price` you send times 100, or the total of the `items`), for every currency. On `cards->charge` it includes any fees your account passes on to the customer.

The cardholder name and the billing address are optional: left out, the charge uses the customer stored with the card. If you send a `country`, a `US` or `CA` address still needs its state fields (below). When the payer is present, pass `cvv` (3 or 4 digits, sent for this one charge and never stored) and what you know of their device: `customerIp`, `userAgent` and `deviceFingerprintId`.

For `US` and `CA` billing addresses, also pass the state fields the API requires: `usState` + `postalCode` (US) or `canadaState` + `postalCode` (CA). The issuer checks both against the card, so the SDK throws `PaylinkValidationException`, naming the missing field, rather than send a charge it cannot verify. `country` is matched without regard to case and is upper-cased before signing, so `us` and `US` are the same country.

### 3-D Secure on a stored card

Ask for 3-D Secure when the payer is present. Four steps:

```php
// 1. Profile the payer's device. Nothing is charged.
$setup = $paylink->cards->setupAuthentication(['cardToken' => 'CRD-9a07']);
// In the payer's browser: load $setup['deviceDataCollectionUrl'] with $setup['accessToken'].

// 2. Charge, passing the reference id and where the issuer returns the payer.
$charge = $paylink->cards->charge([
    'cardToken'                 => 'CRD-9a07',
    'initiator'                 => 'customer',
    'currency'                  => 'USD',
    'price'                     => '100.00',
    'product'                   => 'Order #4120',
    'authenticationReferenceId' => $setup['referenceId'],
    'authenticationReturnUrl'   => 'https://shop.example.com/3ds/return',
    'authenticationChallenge'   => 'preference', // or 'mandate'; optional
]);

if ($charge['requiresAuthentication']) {
    // 3. Nothing was charged and nothing was declined: the issuer wants the payer.
    //    Post $charge['accessToken'] to $charge['stepUpUrl'] in the payer's browser.
    //    When the payer comes back to your return URL:
    $paid = $paylink->cards->completeAuthentication([
        'cardToken'                   => 'CRD-9a07',
        'invoiceId'                   => $charge['invoiceId'],
        'authenticationTransactionId' => $charge['authenticationTransactionId'],
    ]);
    // 4. $paid['paidStatus']; $paid['amount'] is in hundredths of the major unit, like a charge result
} else {
    // The issuer did not challenge: the card was charged.
}
```

Call `setupAuthentication` first: `authenticationReferenceId` comes from it, and `authenticationReferenceId` and `authenticationReturnUrl` go together (the SDK throws `PaylinkValidationException` when only one is set). A charge that sends neither never asks for 3-D Secure.

The issuer's answer is a result, not an error: the API sends a charge that waits for the payer as HTTP 202 with `success` false, and `charge` returns it with `requiresAuthentication` true instead of throwing. Every other charge result carries `requiresAuthentication` false. The `amount` of that result and of `completeAuthentication` follows the same rule (see above). A charge the issuer declines, or an authentication that fails, throws `PaylinkApiException` with status `422` and the gateway's reason in the message; it carries no invoice id, and `$error->raw['reason_code']` has the code. `charge` is retried only when you pass an idempotency key, which the API honors on this call; `setupAuthentication` and `completeAuthentication` are never retried.

### Card data and PCI

The hosted checkout (`invoices->create`) and hosted tokenization keep card data off your servers. `vcc->charge` is different: it takes the card number, expiry and security code in the call itself, so card data passes through your server and your PCI obligations are those of a merchant that handles it. Confirm with your acquirer before you use it, and never log the request. The `amount` it returns is the invoice total in hundredths of the currency's major unit (the `price` you send times 100, or the total of the `items`), for every currency; no customer fees are added to a `vcc->charge`.

### Keeping the card on a payment the payer is already making

When the payer is buying something, you do not need a separate run to store their card. Pass `tokenize => true` to `invoices->create` and one checkout does both: one authorization, the sale stands, and the card is saved from it.

```php
$checkout = $paylink->invoices->create([
    'firstName'   => 'Jane',
    'lastName'    => 'Doe',
    'email'       => 'jane@example.com',
    'orderTitle'  => 'Order #4120',
    'orderAmount' => '250.00',
    'currency'    => 'EGP',
    'tokenize'    => true,
]);

// $checkout['tokenizationId'] identifies the run; the card itself arrives on the
// card_token.created webhook, and you charge it later with cards->charge.
```

`tokenize` is **not part of the signature**, so an integration already live can start sending it without touching its signing code.

The payer ticks a "save my card" consent on the checkout. It governs the card, not the sale: leaving it unticked still completes the payment and simply keeps no card. You hear either way: `card_token.created` carries the token, and a run that ends without one raises `card_token.failed`. Correlate both to the order by `invoice_id`.

It requires card saving to be enabled for your account. The call is refused with `403` otherwise; no invoice is created when it is refused. With `mode` set to `fields` the payer ticks no box of ours, so pass `tokenizationConsentText`, the exact wording you showed them (the SDK throws `PaylinkValidationException` without it).

## Products

Save the things you sell, then charge them by id with `items`. Every call is signed with the version 2 signature, which the SDK always sends.

```php
$beans = $paylink->products->create([
    'name'              => 'Coffee beans 1 kg',
    'price'             => 12345, // an integer in hundredths of the major unit: 123.45. Never a decimal.
    'currency'          => 'USD',
    'description'       => 'Whole beans',
    'unit'              => 'Box', // the name of one of your units, in any case
    'images'            => ['https://cdn.example.com/beans.png'], // up to 8 HTTPS URLs
    'externalReference' => 'sku-1001', // your own id, unique among your products
]);

$page = $paylink->products->list(['page' => 1, 'search' => 'coffee']);
// $page['data']: list of products, $page['meta']: currentPage, lastPage, perPage, total

$one = $paylink->products->retrieve($beans['id']);
$paylink->products->update($beans['id'], ['price' => 11900, 'description' => '']); // '' clears
$paylink->products->delete($beans['id']);
```

A page holds 20 products, oldest first. `search` matches part of the name and `externalReference` matches exactly. `update` takes any of the create fields (at least one); a field left out keeps its value, an empty string clears `description`, `unit` or `externalReference`, and a list of `images` replaces the whole list (`'images' => []` clears it).

Statistics, with `from` and `to` as `YYYY-MM-DD` strings or date objects (a date object is read as its UTC day), and `granularity` (`day`, `week` or `month`, which needs both days, at most 366 days apart) to add a `series`:

```php
$paylink->products->stats(['from' => '2026-05-01', 'to' => '2026-05-31', 'granularity' => 'week']);
// range, products, added, series (optional: periodStart, added)

$paylink->products->retrieveStats($beans['id'], ['from' => '2026-05-01', 'to' => '2026-05-31']);
// range, payRequests, quantitySold, revenue (currency, amount), firstSoldAt, lastSoldAt, series

$paylink->products->top(['limit' => 5]); // limit 1 to 10
// range, limit, products (product, quantitySold, revenue)
```

Money is a list of `['currency' => ..., 'amount' => ...]` in minor units, one entry per currency, never summed across currencies. `quantitySold` can have decimals.

Errors are typed: a product that is not yours or does not exist throws `PaylinkNotFoundException` (404); a delete while a pay request or estimate still uses the product throws `PaylinkConflictException` (409), and its message says why; a rejected field, or an `externalReference` another product already has, throws `PaylinkApiException` with status 422 and the field in `errors`.

## Customers

The same surface for the people who pay you.

```php
$customer = $paylink->customers->create([
    'firstName'         => 'John',
    'lastName'          => 'Doe', // names hold letters and spaces only
    'email'             => 'john.doe@example.com', // unique among your customers, deleted ones included
    'phone'             => '+201000000000',
    'currency'          => 'EGP', // defaults to your account currency
    'externalReference' => 'crm-42',
]);

$paylink->customers->list(['search' => 'john', 'externalReference' => 'crm-42']);
$paylink->customers->retrieve($customer['id']);
$paylink->customers->update($customer['id'], ['phone' => '']);
$paylink->customers->delete($customer['id']); // 409 while the customer has pay requests

$paylink->customers->stats(['from' => '2026-01-01', 'to' => '2026-12-31', 'granularity' => 'month']);
// range, customers, added, paying, series (optional: periodStart, added, paying)

$paylink->customers->retrieveStats($customer['id']);
// range, paymentsCount, paid, refunded, lastPaymentAt, openPayRequests, series

$paylink->customers->top();
// range, limit, customers (customer, paymentsCount, paid)
```

Pass the customer's `id` as `customerId` to `invoices->create` to start a payment for the customer. The customer needs a first name, a last name and an email for that; add them with `customers->update` first, or `invoices->create` is refused with a 422 under `customer_id`.

### Creating safely

`products->create` and `customers->create` take an idempotency key as their second argument. The same key with the same request returns the first record, so a retry never makes a second one. A reused key with a different request is always refused with 422 under `idempotency_key` (`PaylinkIdempotencyKeyException`). If you pass no key, the SDK makes one for the call and sends the same key on every retry after a timeout or a 5xx, so these two calls are retried safely without any work from you. Update and delete take no key and are not retried.

## Recurring mandates

```php
$mandate = $paylink->recurring->create(
    [
        'firstName'       => 'Sam',
        'lastName'        => 'Doe',
        'email'           => 'sam@example.com',
        'orderTitle'      => 'Gold subscription',
        'orderAmount'     => '250.00',
        'currency'        => 'USD',
        'cadenceInterval' => 'month',
        'cadenceCount'    => 1,
        'totalCycles'     => 12,
        'consentText'     => 'I authorise recurring monthly charges.',
    ],
    idempotencyKey: 'sub-signup-42',
);

$paylink->recurring->status($mandate['mandateId']);
$paylink->recurring->pause($mandate['mandateId']);
$paylink->recurring->resume($mandate['mandateId']);
$paylink->recurring->cancel($mandate['mandateId']);
```

For an installment plan, let the payer pay early:

```php
$early = $paylink->recurring->payEarly($mandate['mandateId'], 'next'); // or 'remaining'
// Send the payer to $early['checkoutUrl']. $early['amount'] is in minor units of $early['currency'].
```

`next` pays the next installment now and `remaining` pays everything still due. It is refused with `403` when installments are not enabled for your account, and with `422` when the plan cannot be paid early at this moment. The call carries no key and is not retried.

## Idempotency

Retrying a write after a network error or timeout risks performing it twice. To make that safe, pass an `idempotencyKey`: the SDK sends it as the `Idempotency-Key` header. Keys are scoped per integration and capped at 64 characters of printable ASCII, with no space at either end; the SDK refuses any other key with `PaylinkValidationException` before anything is sent. A blank key counts as no key.

What a reused key does depends on the call:

| Call                                                       | Same key, same request               | Same key, different request                                                                                                                        |
| ---------------------------------------------------------- | ------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| `invoices->create`, `vcc->charge`, `cards->charge` (payments) | the first payment, not charged again | **depends on the integration:** a newer integration refuses it with `422` under `idempotency_key`; an older one gets the first payment back anyway |
| `payments->refund`, `recurring->create`                    | the first result                     | refused with `409`                                                                                                                                 |
| `products->create`, `customers->create`                    | the first record                     | always refused with `422` under `idempotency_key`; the SDK makes a key when you pass none                                                          |

Because an older integration quietly returns the first payment for a reused key, **send a new key for every new payment** whichever kind of integration you have. Only these calls honor the header, so only these take a key.

```php
$paylink->vcc->charge([/* card + order fields */], idempotencyKey: 'vcc-order-1234');
$paylink->cards->charge([/* token + order fields */], idempotencyKey: 'tok-order-1234');
$paylink->invoices->create([/* customer + order fields */], idempotencyKey: 'order-1234');
```

The refusals are typed, and every one is still a `PaylinkApiException`:

```php
use GetPayin\Paylink\Core\Exceptions\PaylinkIdempotencyKeyException;

try {
    $paylink->invoices->create($order, idempotencyKey: $key);
} catch (PaylinkIdempotencyKeyException $error) {
    // The key was used for a different request (422): use a new key.
    // $error->getMessage() is GetPayIn's sentence.
}
```

A `cards->charge` or `vcc->charge` that is sent again after a timeout can be answered `422` with "This charge was already submitted with the same idempotency key." and no field errors. A `vcc->charge` sent with no key gets it too when it repeats the same card, amount, currency and purpose, because GetPayIn treats those repeats as the same charge. The SDK throws it as `PaylinkChargeAlreadySubmittedException`. It is not a decline: the first attempt was recorded and may still be running or waiting for the payer. Treat the outcome as unknown, and check the payment against your own records or wait for its webhook before you charge again. The SDK never retries it, and a new charge needs a new key.

A `vcc->charge` answered `422` with `unconfirmed: true` (`charge_unconfirmed`) is thrown as `PaylinkChargeUnconfirmedException`. It means the bank never answered, or an earlier attempt for the same card and amount is still unanswered, so the card may already be charged. It is not a decline: treat the outcome as unknown and check your records or the webhook before you charge again. The SDK never retries it.

A 2xx answer to `cards->charge`, the 3-D Secure `cards->completeAuthentication` or `vcc->charge` is also thrown as `PaylinkChargeUnconfirmedException`, with the status GetPayIn sent, when its body is not a JSON object with a `data` object (a page from a proxy, `{}`, a list, no `data`), when `success` is not `true`, or, on `completeAuthentication` and `vcc->charge`, when `data` lacks or holds `null` for a field GetPayIn always sends: `invoice_id`, `invoice_number`, `amount`, `currency` and `paid_status`, plus `card_token` on `completeAuthentication`. (`cards->charge` has the same rule for those six fields.) An `invoice_id` or `amount` that is not a whole number (for example `"abc"`) is refused the same way. A completed charge is never HTTP 202, so any 202 on `vcc->charge` or `completeAuthentication`, and a 202 on `cards->charge` that is not the request to authenticate, is thrown too, even one that carries every field of a paid charge. A request to authenticate that is missing one of its five details (`invoice_id`, `card_token`, `step_up_url`, `access_token`, `authentication_transaction_id`) is thrown as well. GetPayIn answers a decline with a 4xx, so a 2xx answer that says `success` false is not a decline. The outcome is unknown and the charge may have gone through, so check your records or the webhook before you charge again. The SDK never retries it.

The same three answers to `payments->settle`, `payments->void`, `payments->reverseAuthorization` or `payments->refund` (no `data` object, `success` false, or `data` without `invoice_id` or `paid_status`; `auth_code` and `refund_amount` may be `null`) are thrown as `PaylinkOutcomeUnknownException`, with the status GetPayIn sent: the call may have taken effect, so call `payments->checkStatus` or wait for the webhook before you repeat it. `PaylinkOutcomeUnknownException` is the parent of `PaylinkChargeUnconfirmedException` and `PaylinkChargeAlreadySubmittedException`, so one `catch` covers all three. One `catch` of `PaylinkOutcomeUnknownException` covers the answers that arrive and do not say whether the call took effect, but not every case where the outcome is unknown: a connection error (a timeout or a body cut off) on a write that was not retried, and a 5xx on a call that was sent once (`settle`, `void`, `reverseAuthorization`, `cards->completeAuthentication`, or a `cards->charge`, `vcc->charge` or `payments->refund` without a key), may also have been applied. After any of those on a write, call `payments->checkStatus` or wait for the webhook before you send it again, unless you resend a keyed call with the same key. On a read (`checkStatus`, a list or a get) the same answer is a plain `PaylinkApiException` with the status GetPayIn sent, because nothing changed. None of these is retried. A charge that waits for the payer to authenticate (HTTP 202) is still a result, not an error.

A body that is cut off, or a timeout, is a `PaylinkConnectionException`, not one of these. On a call the SDK never retries (`settle`, `void`, `reverseAuthorization`, a `cards->charge`, `vcc->charge` or `payments->refund` sent without an idempotency key, and the 3-D Secure calls), a `PaylinkConnectionException` means the outcome is unknown: the request may have reached GetPayIn. Check the payment before you repeat the call.

## Signature versions

Every signed request carries two signatures: `signature` (version 1, the values joined in a fixed order) and `signature_v2` (version 2, each value signed by name together with the endpoint it is for). The SDK sends both on every call, so one call works whether your integration still accepts version 1 or requires version 2. You do not choose or configure anything. Webhooks and return links carry both signatures too, and the SDK checks version 2 whenever it is present.

Text values are trimmed the way GetPayIn trims them (white space and invisible characters such as a no-break space, a zero-width space and the left-to-right and right-to-left marks) before they are signed and sent. Products and customers are signed with version 2 only.

## Verifying webhooks

Pass the **raw request body** (or a decoded array) to `verify()`. Every delivery carries two signatures, and `verify` checks the stronger one:

- `signature_v2` signs every field by name, **together with the event name**, and names the kind of message it is for. It is required by default, and a mismatch is never retried against the older signature.
- `signature` (version 1) does not cover the event name. Version 2 binds each value to its field and to the event, so the SDK trusts more fields under it. Version 1 is checked only when you pass `requireSignatureV2: false` and the payload has no `signature_v2`, and only against the exact shape GetPayIn sends.

```php
use GetPayin\Paylink\Core\Exceptions\PaylinkSignatureException;
use GetPayin\Paylink\Core\Webhook\WebhookEventType;

try {
    $event = $paylink->webhooks->verify(file_get_contents('php://input'));
    // $event->event, $event->invoiceId, $event->success, $event->externalReference, $event->raw, ...
} catch (PaylinkSignatureException) {
    http_response_code(400);
    exit;
}

if ($event->type() === WebhookEventType::InvoicePaid) {
    // Fulfil the order.
}
```

A payload without `signature_v2` throws `PaylinkSignatureException` (`isValid` returns `false`). Pass `requireSignatureV2: false` to accept a payload that carries only the version 1 `signature`. A payload value that cannot be turned into text for signing, such as a number too large to hold (`1e400`), is refused the same way.

What you can trust on the result:

- `$event->signatureVersion` is `2` or `1`. At **version 2**, every field the signature covers is verified, `event` included.
- At **version 1**, only `success`, `invoiceId` and `invoiceStatus` are verified. `event` and `message` are `null`; the name and text the payload claims are on `unverifiedEvent` and `unverifiedMessage`. Everything else stays on `raw` and is not authenticated.
- `eventTriggeredAt`, `timezone`, `authCode`, `refundAmount` and `refundCurrency` are delivered **outside both signatures**. Use them as information, not proof. For a refund, confirm the amount against your own refund record or the GetPayIn dashboard if it matters: `payments->checkStatus` does not return an amount.

> GetPayIn webhook signatures carry no timestamp, so verifying one does not tell you whether you have already handled the delivery. Pair it with your own idempotency keyed on `invoice_id`.

## Return links

After paying, the payer is sent back to your `redirectionUrl` (or, for a mobile app integration, to your app's return link) with the outcome on the address. `returnLinks->verify` checks it the same way. On your server, pass it the query parameters as an array, `$request->query()` in Laravel or `$_GET` in plain PHP: that is the array your code reads, so it is the one to verify.

The `redirectionUrl` you register for a payment must not contain a `#fragment`. The result parameters are added to it as a query string, and a fragment is never sent to your server. A link you pass to `verify` as a string is refused when it contains a `#`.

```php
$link = $paylink->returnLinks->verify($request->query(), [
    'context' => 'redirect', // 'app_return' for a mobile app's return link
    'expectedState' => $session->get('returnState'), // the returnState you sent
    // 'requireSignatureV2' => false, // only if your integration does not send signature_v2
]);

$link->success; // bool
$link->invoiceId;
$link->externalReference; // signed, when you sent one
```

Act on the values in the returned result (`$link->success`, `$link->invoiceId` and the rest), not on the request's own parameters: only the returned values were verified. Check that `$link->invoiceId` is the `invoiceId` you stored for the order when you called `invoices->create`.

`$link->unverifiedAuthCode` and `$link->unverifiedCardToken` are the `auth_code` and `card_token` the link carried. Neither is covered by a signature, so use them as information only.

`$request->fullUrl()`, `getQueryString()` and `getRequestUri()` can differ from what PHP parsed into `$request->query()`, so they are not the input for a server-side check. PHP and the framework may rename, merge or drop parameters before your code sees them, and a check on the text cannot see a parameter that is already gone. The string form (the whole address, or just its query string) is for a link your app received itself, such as an app deep link your app posts to your server. Even then, only the returned values count.

`success`, `invoice_id`, `invoice_status`, `message` and `external_reference` are signed, and verified under `signature_v2`. Under version 1 only `success`, `invoiceId` and `invoiceStatus` are: `message` and `externalReference` are `null` and the text the link claims is on `unverifiedMessage`. `state` is returned unsigned for your own check, and `expectedState` makes that check for you. Other fields on the link are not verified. As with webhooks, a link that carries `signature_v2` must verify under it. Like `webhooks->verify`, a return link that carries none is refused by default; pass `'requireSignatureV2' => false` to accept a version 1 link.

If you do not want the `state` check, leave `expectedState` out of the options. A key that is present with a `null` or empty value is refused, because it usually means the state you stored was lost and skipping the check would accept any `state`. An option the SDK does not know is refused for the same reason. A parameter the verifier reads must be a single string or number: when you pass the parameters as an array, a repeated or bracketed name that your framework parsed into a list is refused, and so is a name repeated in a link. PHP renames some query names when it reads them (a `.`, a space, a `+` or an unmatched `[` becomes `_`, and a name is cut at a NUL), so `invoice.status` reaches your code as `invoice_status`. A link with such a name for a parameter the verifier reads is refused when you pass it as a string, since the verified value and the one your code reads would not be the same. When you pass a string, the SDK reads it again with PHP's own parser and refuses what it can see PHP would read differently: a renamed or cut name, a name nested deeper than PHP allows, a link with more pairs than `max_input_vars`, a string that is neither an address nor a bare query, a second `?` and a `#`. A string must start with `scheme://` or `/`, or be a bare query, which may begin with a single `?` (the form of `location.search`); an address may hold `=` or a separator in its path, unless PHP would read a parameter the verifier uses out of it with a different value, which is refused. Text before the first `?` that is not an address is refused. GetPayIn percent-encodes every value it adds, so the query of your own return address (for example `myapp://r?source=checkout`) must percent-encode any `?` and `#` it holds, or the link is refused. A raw `;` is part of a value and is accepted when `arg_separator.input` is the default `&`; it splits the query only when that setting contains `;`, and then the link is refused if the split changes a parameter the verifier reads. Percent-encode it either way. It cannot see what PHP dropped before the string reached you, which is why the array form is the check for a server.

Laravel's default middleware changes the array you pass: `TrimStrings` trims every value and `ConvertEmptyStringsToNull` turns an empty one into `null`. A `null` in a signed parameter is read as an empty string, the way GetPayIn signs an empty value, so a link with an empty `message` still verifies. The values GetPayIn puts on a link have no white space at either end, so trimming leaves them as they are.

The array form and the returned values are what keep the check independent of how PHP is served. The guidance above was checked with php-fpm behind nginx, PHP's built-in server and FrankenPHP.

A payer controls their own browser, so treat the webhook as the record of the payment and the return link as what to show them.

## Error handling

Every failure extends `GetPayin\Paylink\Core\Exceptions\PaylinkException`:

| Error                                       | When                                                                                                                                                                                                                                                                                                                           |
| ------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `PaylinkConfigException`                    | Invalid client configuration (missing tokens, non-positive timeout).                                                                                                                                                                                                                                                           |
| `PaylinkApiException`                       | The API returned an error. Carries `status`, `errors`, `raw`, `retryAfterMs`, and `isNotFound()` (404), `isIdempotencyConflict()` (409), `isIdempotencyKeyRejected()` (422 under `idempotency_key`), `isRateLimited()` (429), `isForbidden()` (403, e.g. card saving or recurring payments not enabled). `getMessage()` is GetPayIn's own explanation. |
| `PaylinkNotFoundException`                  | A `PaylinkApiException` for 404.                                                                                                                                                                                                                                                                                               |
| `PaylinkConflictException`                  | A `PaylinkApiException` for 409: a refund or recurring request reused with different terms, or a delete of something still in use.                                                                                                                                                                                              |
| `PaylinkIdempotencyKeyException`            | A `PaylinkApiException` for 422 under `idempotency_key`: the key was used for a different request. Send a new key.                                                                                                                                                                                                              |
| `PaylinkOutcomeUnknownException` | A `PaylinkApiException` for an answer that does not say whether a call took effect: a 2xx answer to `payments->settle`, `void`, `reverseAuthorization` or `refund` whose body is not a JSON object with a `data` object, that says `success` false, or whose `data` lacks `invoice_id` or `paid_status`, with the status GetPayIn sent. Check the payment with `payments->checkStatus` or the webhook before you repeat the call. Never retried. Its subclasses are the two rows below. |
| `PaylinkChargeAlreadySubmittedException` | A `PaylinkOutcomeUnknownException` for the 422 "This charge was already submitted with the same idempotency key.": the first attempt was recorded and its outcome is unknown. Check your records or the webhook before charging again. Never retried. |
| `PaylinkChargeUnconfirmedException` | A `PaylinkOutcomeUnknownException` for a `vcc->charge` 422 with `unconfirmed: true` (`charge_unconfirmed`): the bank did not answer, or an earlier attempt for the same card and amount is still unanswered, so the card may already be charged. Also thrown, with the status GetPayIn sent, for a 2xx answer to `cards->charge`, `cards->completeAuthentication` or `vcc->charge` whose body is not a JSON object with a `data` object, whose `success` is not `true`, or whose `data` lacks a field GetPayIn always sends or has an `invoice_id` or `amount` that is not a whole number. Any 202 on `vcc->charge` or `cards->completeAuthentication`, and a 202 on `cards->charge` that is not the request to authenticate, is thrown too, and so is a request to authenticate that is missing one of its five details. It is not a decline. Check your records or the webhook before charging again. Never retried. |
| `PaylinkValidationException`                | Thrown before sending when the parameters cannot make a valid call (a US or CA address without its state, an idempotency key over 64 characters or not printable ASCII, a missing payer field, bad `items`). Carries `field`.                                                                                                   |
| `PaylinkSignatureException`                 | A webhook or return link signature did not verify.                                                                                                                                                                                                                                                                              |
| `PaylinkConnectionException` | Network failure, timeout or a body cut off (no complete HTTP response). On a call the SDK never retries, the outcome is unknown: the request may have reached GetPayIn. |

```php
use GetPayin\Paylink\Core\Exceptions\PaylinkApiException;

try {
    $paylink->payments->refund(['invoiceId' => 12345, 'amount' => '10.00']);
} catch (PaylinkApiException $error) {
    if ($error->isIdempotencyConflict()) {
        // a refund with this idempotency key already exists
    }
}
```

## Retries and rate limiting

Every integration endpoint is rate limited server-side, so 429s are an expected condition under burst traffic rather than an edge case. The SDK retries transient failures — **429, 5xx, connection errors, and timeouts** — with exponential backoff and full jitter, honoring GetPayIn's `Retry-After` header when present.

**A request is only ever replayed when replaying it cannot double-charge:**

| Replayed                                                                                                           | Not replayed                                                                                                 |
| ------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------ |
| All `GET`s (`recurring->status`, every product and customer read)                                                  | `vcc->charge`, `cards->charge`, `invoices->create` without a key                                             |
| `payments->checkStatus` (a pure read, no key needed)                                                               | `recurring->create`, `payments->refund` without a key                                                        |
| `invoices->create`, `vcc->charge`, `cards->charge`, `payments->refund`, `recurring->create`, when you pass a key   | `payments->settle`, `payments->void`, `payments->reverseAuthorization`, with or without a key                |
| `products->create`, `customers->create` (the SDK makes a key)                                                     | `cards->createTokenization`, `cards->setupAuthentication`, `cards->completeAuthentication`, `cards->revoke` |
|                                                                                                                    | `recurring->cancel` / `pause` / `resume` / `payEarly`                                                        |
|                                                                                                                    | `products` and `customers` `update` and `delete`                                                             |

A key makes a retry safe only where the API honors it: it then returns the first result for the same request. The API does not read a key on `settle`, `void` and `reverseAuthorization`, so those take none and are never retried. If the answer to a settle is lost, call `payments->checkStatus` before you capture again.

So to make a refund safely retryable, pass an idempotency key, otherwise a failed refund surfaces immediately and is yours to handle:

```php
$paylink->payments->refund(
    ['invoiceId' => 12345, 'amount' => '10.50'],
    idempotencyKey: 'refund-order-1234', // now retried on 429/5xx
);
```

Tune or disable retries per client:

```php
new PaylinkClient(publicToken: $pub, hashToken: $secret, maxRetries: 0); // off
```

`timeoutMs` applies to **each attempt**, so worst-case wall time is roughly `(maxRetries + 1) × timeoutMs` plus backoff. For requests the SDK will not replay, `PaylinkApiException::$retryAfterMs` exposes GetPayIn's backoff hint (milliseconds) so you can schedule your own retry:

```php
} catch (PaylinkApiException $error) {
    if ($error->isRateLimited()) {
        // reschedule using $error->retryAfterMs
    }
}
```

## Amounts and precision

Signatures are computed over the exact bytes sent on the wire. To avoid any floating-point ambiguity, **pass monetary amounts as strings** (e.g. `'10.50'`). Integers are accepted and stringified, but strings give you full control.

## Logging

The SDK logs to any [PSR-3](https://www.php-fig.org/psr/psr-3/) logger you pass — retries at `warning`, exhausted retries at `error`, rejected webhooks at `warning`, and a timed `info` line per request. Every context array is masked, so a token, secret, signature, or card field never reaches the log. With no logger, output is silently discarded.

In Laravel, point it at a dedicated channel:

```php
// config/logging.php
'channels' => [
    'paylink' => [
        'driver' => 'daily',
        'path' => storage_path('logs/paylink.log'),
        'level' => 'debug',
        'days' => 14,
    ],
],
```

```php
use Illuminate\Support\Facades\Log;

$paylink = new PaylinkClient(
    publicToken: config('services.paylink.public_token'),
    hashToken: config('services.paylink.hash_token'),
    logger: Log::channel('paylink'),
);
```

Outside Laravel, pass a Monolog logger (or any PSR-3 implementation) the same way.

## Using it inside Laravel

The package ships an **auto-discovered** service provider and a `Paylink` facade — no manual wiring. Set the credentials in your environment:

```dotenv
PAYLINK_PUBLIC_TOKEN=pub_...
PAYLINK_HASH_TOKEN=secret_...
PAYLINK_LOG_CHANNEL=paylink
```

Then inject the configured client — **constructor injection** is the idiomatic way, and the container resolves the singleton from your config:

```php
use GetPayin\Paylink\Core\PaylinkClient;
use Illuminate\Http\RedirectResponse;

final class CheckoutController
{
    public function __construct(
        private readonly PaylinkClient $paylink,
    ) {}

    public function store(): RedirectResponse
    {
        $checkout = $this->paylink->invoices->create([
            'firstName'   => 'John',
            'lastName'    => 'Doe',
            'email'       => 'john@example.com',
            'orderTitle'  => 'Gold Plan',
            'orderAmount' => '250.00',
            'currency'    => 'USD',
        ]);

        return redirect()->away($checkout['checkoutUrl']);
    }
}
```

Method injection (route actions, jobs, listeners) and the facade resolve the same singleton:

```php
use GetPayin\Paylink\Core\Exceptions\PaylinkSignatureException;
use GetPayin\Paylink\Core\PaylinkClient;
use GetPayin\Paylink\Laravel\Facades\Paylink;

public function checkout(PaylinkClient $paylink)
{
    return $paylink->invoices->create([/* ... */]);
}

Paylink::invoices()->create([/* ... */]);

try {
    $event = Paylink::webhooks()->verify(request()->getContent());
} catch (PaylinkSignatureException) {
    abort(400);
}
```

The provider binds the client through `LaravelHttpTransport` (Laravel's HTTP client, so `Http::fake()` works in tests) and logs to your configured channel. Publish the config to tune it:

```bash
php artisan vendor:publish --tag=paylink-config
```

Outside auto-discovery (or to run more than one integration), construct the client directly and pass any transport — implement `GetPayin\Paylink\Core\Http\Transport` to plug in Guzzle, a PSR-18 client, or a fake:

```php
use GetPayin\Paylink\Laravel\LaravelHttpTransport;

$paylink = new PaylinkClient(
    publicToken: config('paylink.public_token'),
    hashToken: config('paylink.hash_token'),
    transport: new LaravelHttpTransport(),
    logger: Log::channel('paylink'),
);
```

## Security

- `hashToken` is a signing secret. Never ship it to a browser, a mobile app, or a client bundle. It is redacted from `var_dump()` and `json_encode()` on the client, but load it from an environment variable or secret manager and never log it.
- `vcc->charge` accepts raw PAN/CVV, which puts your server in PCI scope. Prefer the hosted checkout (`invoices->create`), hosted tokenization (`cards->createTokenization`) or card tokens where possible.
- Tools that record outgoing HTTP requests, such as Laravel Telescope's HTTP client watcher or a logging middleware, would store the card number and security code that `vcc->charge` sends, so turn them off for that call or use the cURL transport.

See [SECURITY.md](SECURITY.md) for the full security policy and how to report a vulnerability privately.

## API reference

The full HTTP API — endpoints, fields, error codes, and test cards — is documented in the GetPayIn API reference: <https://pay.getpayin.com/docs/payment_integration/index.html>

## Development

```bash
composer install
composer check   # pint (lint) + phpstan (level 7) + pest
```

See [CONTRIBUTING.md](CONTRIBUTING.md) — the signing contract and how to keep it in sync with GetPayIn.

## License

MIT — see [LICENSE](LICENSE).
