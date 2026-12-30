<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

/**
 * One endpoint's signing contract: the HTTP `method`, the `path`, the
 * `operation` (the route name GetPayIn gives it, which version 2 signatures
 * are bound to), the ordered `fields`, and `countryStateBlock`, which adds the
 * per-country state fields (us_state/canada_state + postal_code) right after the
 * field named by `countryStateAfter` (a wire name), or after the last field when
 * none is named.
 * `idempotent` marks an endpoint that honors the `Idempotency-Key` header. Only
 * on those does a key make a request safe to retry, and only those are sent the
 * key: the API ignores it on settle, void and reverse, so sending one of
 * those again after a lost answer could act twice.
 */
final class EndpointSpec
{
    /**
     * @param  array<int, FieldSpec>  $fields
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $operation,
        public readonly array $fields,
        public readonly bool $countryStateBlock = false,
        public readonly bool $idempotent = false,
        public readonly ?string $countryStateAfter = null,
    ) {}
}
