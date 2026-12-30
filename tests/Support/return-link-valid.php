<?php

declare(strict_types=1);

use GetPayin\Paylink\Core\PaylinkClient;

/**
 * Prints "1" when the link in the first argument verifies and "0" when it does
 * not. A test runs this in a subprocess so it can set `arg_separator.input`,
 * which PHP only accepts at startup.
 */
require __DIR__ . '/../../vendor/autoload.php';

$client = new PaylinkClient(publicToken: 'test_public_token', hashToken: 'test_hash_token_abc123');

echo $client->returnLinks->isValid($argv[1], ['context' => 'redirect']) ? '1' : '0';
