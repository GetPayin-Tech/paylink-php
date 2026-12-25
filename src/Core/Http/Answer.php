<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Http;

/**
 * A successful answer: the HTTP status the API sent and what the call resolves
 * with (the whole envelope, its `data`, or the whole body).
 */
final class Answer
{
    public function __construct(
        public readonly int $status,
        public readonly mixed $body,
    ) {}
}
