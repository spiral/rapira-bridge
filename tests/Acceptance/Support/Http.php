<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance\Support;

/**
 * A minimal cURL client for the acceptance tests.
 */
final class Http
{
    /**
     * @param list<string> $headers Raw header lines.
     */
    public static function request(string $method, string $url, string $body = '', array $headers = []): Response
    {
        // A HEAD response has no body to wait for, which cURL learns from NOBODY alone.
        return self::send($url, $method === 'HEAD' ? [\CURLOPT_NOBODY => true, \CURLOPT_HTTPHEADER => $headers] : [
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_POSTFIELDS => $body,
            \CURLOPT_HTTPHEADER => $headers,
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    public static function multipart(
        string $url,
        array $fields,
        string $fileField,
        string $fileName,
        string $contents,
    ): Response {
        return self::send($url, [
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => $fields + [$fileField => new \CURLStringFile($contents, $fileName, 'text/plain')],
        ]);
    }

    /**
     * @param array<int, mixed> $options
     */
    private static function send(string $url, array $options): Response
    {
        $headers = [];
        $curl = \curl_init($url);
        \curl_setopt_array($curl, $options + [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_TIMEOUT => 10,
            \CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $line) use (&$headers): int {
                $parts = \explode(':', $line, 2);
                \count($parts) === 2 and $headers[\strtolower(\trim($parts[0]))][] = \trim($parts[1]);

                return \strlen($line);
            },
        ]);

        $body = \curl_exec($curl);
        $body === false and throw new \RuntimeException(\sprintf('Request to %s failed: %s', $url, \curl_error($curl)));

        return new Response(
            (int) \curl_getinfo($curl, \CURLINFO_HTTP_CODE),
            (string) $body,
            $headers,
            (float) \curl_getinfo($curl, \CURLINFO_STARTTRANSFER_TIME),
        );
    }
}
