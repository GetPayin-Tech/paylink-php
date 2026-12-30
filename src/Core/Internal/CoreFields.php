<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

/**
 * The four fields every webhook and return link signs, and the shapes GetPayIn
 * really sends them in.
 *
 * Version 2 binds each value to its field and to the event, so the SDK trusts
 * more fields under it. Under version 1 the core fields are held to their real
 * shapes before the signature is compared.
 */
final class CoreFields
{
    /**
     * Every `invoice_status` a webhook or return link can carry: the paid
     * statuses, plus the authorization statuses a payment that is only held
     * reports.
     */
    private const KNOWN_INVOICE_STATUSES = [
        'UNPAID',
        'PARTIALLY_PAID',
        'PARTIALLY_CAPTURED',
        'PAID',
        'VOIDED',
        'REVERSED',
        'REFUNDED',
        'PARTIALLY_REFUNDED',
        'AUTHORIZED',
        'CAPTURED',
    ];

    /** The largest invoice id read as a whole number: eighteen digits, as in the text form. */
    private const MAX_INVOICE_ID = 999_999_999_999_999_999;

    /**
     * Whether the four core fields have the shape GetPayIn sends: `success` is
     * `0` or `1`, `invoice_id` is a positive whole number, `invoice_status` is one
     * of the known statuses, and `message` is text or absent.
     */
    public static function hasValidShape(mixed $success, mixed $invoiceId, mixed $invoiceStatus, mixed $message): bool
    {
        $successOk = $success === 0 || $success === 1 || $success === '0' || $success === '1';

        $invoiceIdOk = (is_int($invoiceId) && $invoiceId > 0 && $invoiceId <= self::MAX_INVOICE_ID)
            || (is_string($invoiceId) && preg_match('/^[1-9][0-9]{0,17}\z/', $invoiceId) === 1);

        $statusOk = is_string($invoiceStatus) && in_array($invoiceStatus, self::KNOWN_INVOICE_STATUSES, true);

        $messageOk = $message === null || is_string($message);

        return $successOk && $invoiceIdOk && $statusOk && $messageOk;
    }
}
