<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when the API answers 409. A refund or a recurring request answers 409
 * when its key or reference was already used with different terms; a delete
 * answers 409 while the record is still in use. `getMessage()` is GetPayIn's
 * explanation, so show it to whoever can act on it.
 */
class PaylinkConflictException extends PaylinkApiException {}
