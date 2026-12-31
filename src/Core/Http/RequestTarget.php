<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core\Http;

/**
 * How a request address is written in an error message: the scheme, host, port
 * and path, without the query string, any fragment or any user info.
 */
final class RequestTarget
{
    /**
     * The scheme, host, port and path of the address. An address that cannot be
     * read is described as `the request address`.
     */
    public static function describe(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return 'the request address';
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '//';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $scheme . $parts['host'] . $port . ($parts['path'] ?? '');
    }

    /**
     * The message with every occurrence of the full address replaced by
     * {@see describe()}, for an underlying error message that quotes the address
     * it was given. The query string and fragment of any other address in the
     * message are removed as well.
     */
    public static function scrub(string $message, string $url): string
    {
        if ($url !== '') {
            $message = str_replace($url, self::describe($url), $message);
        }

        return (string) preg_replace('~([a-z][a-z0-9+.-]*://[^\s?#]+)[?#]\S*~i', '$1', $message);
    }
}
