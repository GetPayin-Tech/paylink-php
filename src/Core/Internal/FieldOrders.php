<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

/**
 * The signed-field registry. Each factory returns the request fields for one
 * endpoint in the EXACT order the version 1 signature is built from them
 * (minus `token`/`signature`, and minus `payment_mode` where noted). Getting
 * this order right is the whole job of the SDK; the shared golden vectors in
 * tests/fixtures pin it.
 *
 * Rules encoded here, as the API documents them:
 *  - Absent optional fields (null at call time) are skipped entirely,
 *    contributing nothing to the body or the signature.
 *  - `signed: false` fields (payment_mode) are sent in the body but excluded
 *    from the signature.
 *  - `countryStateBlock` appends the per-country state fields after the listed
 *    fields: US -> us_state, postal_code; CA -> canada_state, postal_code.
 */
final class FieldOrders
{
    public static function invoiceCreate(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/init', 'integration.v2.init', [
            new FieldSpec('firstName', 'first_name'),
            new FieldSpec('lastName', 'last_name'),
            new FieldSpec('email', 'email'),
            new FieldSpec('orderTitle', 'order_title'),
            new FieldSpec('orderAmount', 'order_amount'),
            new FieldSpec('address', 'address'),
            new FieldSpec('city', 'city'),
            new FieldSpec('country', 'country'),
            new FieldSpec('state', 'state'),
            new FieldSpec('currency', 'currency'),
            new FieldSpec('redirectionUrl', 'redirection_url'),
            new FieldSpec('webhookUrl', 'webhook_url'),
            new FieldSpec('orderDetails', 'order_details'),
            new FieldSpec('customerId', 'customer_id', skipBlank: true),
            new FieldSpec('items', 'items', items: true),
            new FieldSpec('paymentMode', 'payment_mode', signed: false),
            new FieldSpec('iframe', 'iframe', signed: false),
            new FieldSpec('installmentsEnabled', 'installments_enabled', signed: false),
            new FieldSpec('installments', 'installments', signed: false),
            new FieldSpec('tokenize', 'tokenize', signed: false),
            new FieldSpec('tokenizationConsentText', 'tokenization_consent_text', signed: false),
            new FieldSpec('mode', 'mode', signed: false),
            new FieldSpec('externalReference', 'external_reference', signed: false),
            new FieldSpec('returnState', 'return_state', signed: false),
        ], idempotent: true);
    }

    public static function paymentVoid(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/integration/void', 'integration.void', [
            new FieldSpec('invoiceId', 'invoice_id'),
        ]);
    }

    public static function paymentRefund(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/integration/refund', 'integration.refund', [
            new FieldSpec('invoiceId', 'invoice_id'),
            new FieldSpec('amount', 'amount'),
        ], idempotent: true);
    }

    public static function paymentSettle(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/integration/settle', 'integration.settle', [
            new FieldSpec('invoiceId', 'invoice_id'),
            new FieldSpec('amount', 'amount'),
        ]);
    }

    public static function paymentReverseAuthorization(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/integration/reverse-authorization', 'integration.reverse-authorization', [
            new FieldSpec('invoiceId', 'invoice_id'),
        ]);
    }

    public static function paymentCheckStatus(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/integration/check-status', 'integration.check-status', [
            new FieldSpec('invoiceId', 'invoice_id'),
        ]);
    }

    public static function vccCharge(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/vcc/charge', 'integration.v2.vcc.charge', [
            new FieldSpec('firstName', 'first_name'),
            new FieldSpec('lastName', 'last_name'),
            new FieldSpec('email', 'email'),
            new FieldSpec('phone', 'phone'),
            new FieldSpec('currencyId', 'currency_id'),
            new FieldSpec('price', 'price'),
            new FieldSpec('product', 'product'),
            new FieldSpec('referenceNumber', 'reference_number'),
            new FieldSpec('cardNumber', 'card_number'),
            new FieldSpec('cardExpiryMonth', 'card_expiry_month'),
            new FieldSpec('cardExpiryYear', 'card_expiry_year'),
            new FieldSpec('cardCvv', 'card_cvv'),
            new FieldSpec('country', 'country'),
            new FieldSpec('address', 'address'),
            new FieldSpec('city', 'city'),
            new FieldSpec('items', 'items', items: true),
        ], countryStateBlock: true, idempotent: true, countryStateAfter: 'city');
    }

    /**
     * Opens a hosted card tokenization. No card data is sent: the payer enters
     * the card on GetPayIn's checkout. Every field is signed, in the documented
     * order. The API upper-cases `currency` before it checks the signature, so
     * the SDK does too.
     */
    public static function tokenizationCreate(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/tokens/init', 'integration.v2.tokens.init', [
            new FieldSpec('firstName', 'first_name'),
            new FieldSpec('lastName', 'last_name'),
            new FieldSpec('email', 'email'),
            new FieldSpec('customerReference', 'customer_reference'),
            new FieldSpec('externalReference', 'external_reference'),
            new FieldSpec('orderTitle', 'order_title'),
            new FieldSpec('currency', 'currency', uppercase: true),
            new FieldSpec('redirectionUrl', 'redirection_url'),
            new FieldSpec('webhookUrl', 'webhook_url'),
        ]);
    }

    public static function cardCharge(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/tokens/charge', 'integration.v2.tokens.charge', [
            new FieldSpec('cardToken', 'card_token'),
            new FieldSpec('initiator', 'initiator'),
            new FieldSpec('firstName', 'first_name'),
            new FieldSpec('lastName', 'last_name'),
            new FieldSpec('email', 'email'),
            new FieldSpec('currency', 'currency'),
            new FieldSpec('price', 'price'),
            new FieldSpec('product', 'product'),
            new FieldSpec('referenceNumber', 'reference_number'),
            new FieldSpec('country', 'country'),
            new FieldSpec('address', 'address'),
            new FieldSpec('city', 'city'),
            new FieldSpec('cvv', 'cvv'),
            new FieldSpec('customerIp', 'customer_ip'),
            new FieldSpec('userAgent', 'user_agent'),
            new FieldSpec('deviceFingerprintId', 'device_fingerprint_id'),
            new FieldSpec('authenticationReturnUrl', 'authentication_return_url'),
            new FieldSpec('authenticationChallenge', 'authentication_challenge'),
            new FieldSpec('authenticationReferenceId', 'authentication_reference_id'),
            new FieldSpec('items', 'items', items: true),
        ], countryStateBlock: true, idempotent: true, countryStateAfter: 'city');
    }

    /** The first step of a 3-D Secure charge: profile the payer's device. Nothing is charged. */
    public static function cardAuthenticationSetup(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/tokens/authentication/setup', 'integration.v2.tokens.authentication.setup', [
            new FieldSpec('cardToken', 'card_token'),
            new FieldSpec('reference', 'reference'),
        ]);
    }

    /** The last step of a 3-D Secure charge: finish the charge the issuer paused. */
    public static function cardAuthenticationComplete(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/tokens/authentication/complete', 'integration.v2.tokens.authentication.complete', [
            new FieldSpec('cardToken', 'card_token'),
            new FieldSpec('invoiceId', 'invoice_id'),
            new FieldSpec('authenticationTransactionId', 'authentication_transaction_id'),
        ]);
    }

    public static function cardRevoke(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/tokens/revoke', 'integration.v2.tokens.revoke', [
            new FieldSpec('cardToken', 'card_token'),
        ]);
    }

    public static function recurringCreate(): EndpointSpec
    {
        return new EndpointSpec('POST', '/api/v2/integration/recurring/init', 'integration.v2.recurring.init', [
            new FieldSpec('firstName', 'first_name'),
            new FieldSpec('lastName', 'last_name'),
            new FieldSpec('email', 'email'),
            new FieldSpec('orderTitle', 'order_title'),
            new FieldSpec('orderAmount', 'order_amount'),
            new FieldSpec('currency', 'currency'),
            new FieldSpec('cadenceInterval', 'cadence_interval'),
            new FieldSpec('cadenceCount', 'cadence_count'),
            new FieldSpec('totalCycles', 'total_cycles'),
            new FieldSpec('endDate', 'end_date'),
            new FieldSpec('consentText', 'consent_text'),
            new FieldSpec('externalReference', 'external_reference'),
            new FieldSpec('redirectionUrl', 'redirection_url'),
            new FieldSpec('webhookUrl', 'webhook_url'),
        ], idempotent: true);
    }
}
