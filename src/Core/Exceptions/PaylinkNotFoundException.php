<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Exceptions;

/**
 * Thrown when the API answers 404: what the request named does not exist for
 * this integration. `getMessage()` is GetPayIn's explanation.
 */
class PaylinkNotFoundException extends PaylinkApiException {}
