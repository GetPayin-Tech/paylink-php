<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\ReturnLink;

/**
 * A return link whose signature verified.
 *
 * `signatureVersion` 2 means `success`, `invoiceId`, `invoiceStatus`, `message`
 * and `externalReference` are all authenticated. At version 1 only `success`,
 * `invoiceId` and `invoiceStatus` are: `message` and `externalReference` are
 * null (the text the link claims is on `unverifiedMessage`; read the reference
 * from `raw`, knowing it is not authenticated).
 *
 * `unverifiedAuthCode` and `unverifiedCardToken` are the `auth_code` and
 * `card_token` the link carried. Neither is covered by a signature.
 *
 * `state` travels outside both signatures. It is yours to compare, which the
 * `expectedState` option does for you. Other fields on the link are not
 * verified.
 *
 * `raw` holds every parameter the link carried, including your own.
 */
final class VerifiedReturnLink
{
    /**
     * @param  array<string, string>  $raw
     */
    public function __construct(
        public readonly int $signatureVersion,
        public readonly bool $success,
        public readonly int $invoiceId,
        public readonly string $invoiceStatus,
        public readonly array $raw,
        public readonly ?string $message = null,
        public readonly ?string $unverifiedMessage = null,
        public readonly ?string $externalReference = null,
        public readonly ?string $state = null,
        public readonly ?string $unverifiedAuthCode = null,
        public readonly ?string $unverifiedCardToken = null,
    ) {}
}
