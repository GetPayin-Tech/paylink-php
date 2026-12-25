<?php

declare(strict_types=1);

/**
 * Minimal stand-ins for the Illuminate and Guzzle classes {@see GetPayin\Paylink\Laravel\LaravelHttpTransport}
 * touches, so the adapter can be tested where Laravel is not installed. Load this
 * file only when the real classes are missing.
 */

namespace Illuminate\Http\Client {
    use Exception;

    class ConnectionException extends Exception {}
}

namespace Illuminate\Support\Facades {
    use Illuminate\Http\Client\ConnectionException;

    class Http
    {
        public static string $failure = 'cURL error 28: Operation timed out';

        /**
         * @param  array<string, string>  $headers
         */
        public static function withHeaders(array $headers): self
        {
            return new self;
        }

        public function timeout(int $seconds): self
        {
            return $this;
        }

        public function withBody(string $body, string $contentType): self
        {
            return $this;
        }

        public function send(string $method, string $url): never
        {
            throw new ConnectionException(self::$failure);
        }
    }
}
