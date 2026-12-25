<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Internal;

/**
 * One request field: `sdk` is the camelCase key on the SDK request array, `wire`
 * is the snake_case key sent over the wire, and `signed` (default true) marks
 * whether it contributes to the signature: `false` for fields such as
 * `payment_mode` that are sent but excluded. `uppercase` marks a field the
 * server upper-cases before it verifies, such as the `tokens/init` currency, so
 * the SDK signs and sends the upper-cased value. `skipBlank` marks a field the
 * server treats as not sent when it is empty after trimming (`customer_id` on
 * `init`): it is neither sent nor signed. `items` marks the list of saved
 * products a payment may carry: it is sent as a list and signed one `product_id`
 * and one `quantity` per entry, after every other field.
 */
final class FieldSpec
{
    public function __construct(
        public readonly string $sdk,
        public readonly string $wire,
        public readonly bool $signed = true,
        public readonly bool $uppercase = false,
        public readonly bool $skipBlank = false,
        public readonly bool $items = false,
    ) {}
}
