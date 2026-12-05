<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\GrpcAcceptance;

use Rapira\Sdk\Common\Mode;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Testo\Assert;
use Testo\Filter\Group;
use Testo\Test;

/**
 * Real gRPC-Web calls against `tests/App` served by the `rapira` binary from `grpc.toml`: the gRPC pool
 * runs in dispatcher mode next to the HTTP pool the harness probes for readiness.
 */
#[Test]
#[Group('acceptance')]
#[RunRapira(mode: Mode::Dispatcher, address: '127.0.0.1:8092', readyTimeout: 15.0)]
final class DispatcherModeTest
{
    private const ENDPOINT = 'http://127.0.0.1:50951/rapira.test.Echo/Ping';

    public function answersUnaryCall(): void
    {
        $response = self::call('hello', 'trace-1');

        Assert::same($response['message'], "\x0a\x05hello");
        Assert::same($response['headers']['x-handled-by'] ?? null, 'spiral');
        Assert::string($response['trailers'])->contains('grpc-status: 0')->contains('x-request-id: trace-1');
    }

    public function grpcExceptionFailsTheCallAndKeepsServing(): void
    {
        $failed = self::call('reject');
        $next = self::call('next');

        Assert::same($failed['message'], '');
        Assert::string($failed['trailers'])->contains('grpc-status: 3')->contains('grpc-message: Rejected.');
        Assert::same($next['message'], "\x0a\x04next");
    }

    public function failureIsAnsweredInternalAndKeepsServing(): void
    {
        $failed = self::call('crash');
        $next = self::call('next');

        Assert::same($failed['message'], '');
        Assert::string($failed['trailers'])->contains('grpc-status: 13');
        Assert::same($next['message'], "\x0a\x04next");
    }

    /**
     * Sends a `rapira.test.EchoMessage` over gRPC-Web: plain HTTP/1.1, so cURL needs no HTTP/2 or protobuf.
     *
     * @return array{message: string, headers: array<lowercase-string, string>, trailers: string}
     */
    private static function call(string $value, ?string $requestId = null): array
    {
        $message = "\x0a" . \chr(\strlen($value)) . $value;
        $requestHeaders = ['Content-Type: application/grpc-web+proto', 'X-Grpc-Web: 1'];
        $requestId === null or $requestHeaders[] = 'x-request-id: ' . $requestId;

        $headers = [];
        $curl = \curl_init(self::ENDPOINT);
        \curl_setopt_array($curl, [
            \CURLOPT_POST => true,
            // One uncompressed message frame: a flag byte and the big-endian length.
            \CURLOPT_POSTFIELDS => "\x00" . \pack('N', \strlen($message)) . $message,
            \CURLOPT_HTTPHEADER => $requestHeaders,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_TIMEOUT => 10,
            \CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $line) use (&$headers): int {
                $parts = \explode(':', $line, 2);
                \count($parts) === 2 and $headers[\strtolower(\trim($parts[0]))] = \trim($parts[1]);

                return \strlen($line);
            },
        ]);

        $body = \curl_exec($curl);
        Assert::same(\curl_getinfo($curl, \CURLINFO_HTTP_CODE), 200, \curl_error($curl));
        Assert::string($body);

        // The response is a sequence of frames; the trailer frame has the high bit of its flag byte set.
        $response = '';
        $trailers = '';
        for ($offset = 0; $offset < \strlen($body);) {
            $length = \unpack('N', \substr($body, $offset + 1, 4))[1];
            $frame = \substr($body, $offset + 5, $length);
            (\ord($body[$offset]) & 0x80) === 0 ? $response .= $frame : $trailers .= $frame;
            $offset += 5 + $length;
        }

        return ['message' => $response, 'headers' => $headers, 'trailers' => $trailers];
    }
}
