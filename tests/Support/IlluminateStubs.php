<?php

declare(strict_types=1);

/**
 * Minimal stand-ins for the Illuminate and Guzzle classes {@see GetPayin\Paylink\Laravel\LaravelHttpTransport}
 * touches, so the adapter can be tested where Laravel is not installed. Load this
 * file only when the real classes are missing.
 */

namespace GuzzleHttp\Exception {
    use RuntimeException;

    class TransferException extends RuntimeException {}

    class RequestException extends TransferException
    {
        public function __construct(string $message = '', mixed $request = null, private ?object $response = null)
        {
            parent::__construct($message);
        }

        public function hasResponse(): bool
        {
            return $this->response !== null;
        }

        public function getResponse(): ?object
        {
            return $this->response;
        }
    }

    class BadResponseException extends RequestException {}

    class ClientException extends BadResponseException {}

    class ServerException extends BadResponseException {}
}

namespace GuzzleHttp {
    class TransferStats
    {
        public function __construct(private mixed $handlerErrorData = null) {}

        public function getHandlerErrorData(): mixed
        {
            return $this->handlerErrorData;
        }
    }
}

namespace GuzzleHttp\Psr7 {
    class Response
    {
        /**
         * @param  array<string, array<int, string>>  $headers
         */
        public function __construct(private int $status = 200, private string $body = '', private array $headers = []) {}

        public function getStatusCode(): int
        {
            return $this->status;
        }

        public function getBody(): string
        {
            return $this->body;
        }

        /**
         * @return array<string, array<int, string>>
         */
        public function getHeaders(): array
        {
            return $this->headers;
        }
    }
}

namespace Illuminate\Http\Client {
    use Exception;

    class ConnectionException extends Exception {}

    class Response
    {
        public ?object $transferStats = null;

        /**
         * @param  array<string, array<int, string>>  $headers
         */
        public function __construct(private int $status = 200, private string $body = '', private array $headers = []) {}

        public function status(): int
        {
            return $this->status;
        }

        public function body(): string
        {
            return $this->body;
        }

        /**
         * @return array<string, array<int, string>>
         */
        public function headers(): array
        {
            return $this->headers;
        }
    }

    class RequestException extends Exception
    {
        public function __construct(public ?Response $response = null)
        {
            parent::__construct('HTTP request returned status code ' . ($response?->status() ?? 0));
        }
    }
}

namespace Illuminate\Support\Facades {
    use Illuminate\Http\Client\ConnectionException;
    use Illuminate\Http\Client\Response;

    class Http
    {
        public static string $failure = 'cURL error 28: Operation timed out';

        public static ?\Throwable $throw = null;

        public static ?Response $reply = null;

        public static bool $redirectsDisabled = false;

        /**
         * @param  array<string, string>  $headers
         */
        public static function withHeaders(array $headers): self
        {
            return new self;
        }

        public function withoutRedirecting(): self
        {
            self::$redirectsDisabled = true;

            return $this;
        }

        public function timeout(int $seconds): self
        {
            return $this;
        }

        public function withBody(string $body, string $contentType): self
        {
            return $this;
        }

        public function send(string $method, string $url): Response
        {
            if (self::$reply !== null) {
                return self::$reply;
            }

            throw self::$throw ?? new ConnectionException(self::$failure);
        }
    }
}
