<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance;

use Rapira\Sdk\Common\Mode;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Spiral\RapiraBridge\Tests\Acceptance\Support\Http;
use Spiral\RapiraBridge\Tests\Acceptance\Support\TracingTests;
use Testo\Assert;
use Testo\Filter\Group;
use Testo\Test;

/**
 * Real HTTP requests against `tests/App` served by the `rapira` binary in dispatcher mode.
 */
#[Test]
#[Group('acceptance')]
#[RunRapira(mode: Mode::Dispatcher, address: self::ADDRESS, readyTimeout: 15.0)]
final class DispatcherModeTest
{
    use TracingTests;

    private const ADDRESS = '127.0.0.1:8091';

    public function processRunsInTheDispatcherMode(): void
    {
        $response = Http::request('GET', self::url('/mode'));

        Assert::same($response->status, 200);
        Assert::same($response->body, 'Dispatcher');
    }

    public function servesGetRequest(): void
    {
        $response = Http::request('GET', self::url('/hello?name=Spiral'));

        Assert::same($response->status, 200);
        Assert::same($response->body, 'Hello, Spiral');
    }

    public function passesRequestData(): void
    {
        $response = Http::request(
            'POST',
            self::url('/echo?page=2'),
            'name=Rapira',
            ['Content-Type: application/x-www-form-urlencoded', 'X-Probe: probe', 'Cookie: sid=abc'],
        );

        Assert::same($response->status, 200);
        $data = \json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);
        Assert::same($data['method'], 'POST');
        Assert::same($data['query'], ['page' => '2']);
        Assert::same($data['parsed'], ['name' => 'Rapira']);
        Assert::same($data['cookies'], ['sid' => 'abc']);
        Assert::same($data['header'], 'probe');
        Assert::same($data['remote'], '127.0.0.1');
    }

    public function passesMultipartUploads(): void
    {
        $response = Http::multipart(self::url('/echo'), ['title' => 'report'], 'document', 'report.txt', 'file contents');

        Assert::same($response->status, 200);
        $data = \json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);
        Assert::same($data['parsed'], ['title' => 'report']);
        Assert::same($data['files'], ['document' => ['name' => 'report.txt', 'size' => 13, 'content' => 'file contents']]);
    }

    public function writesResponseHeaders(): void
    {
        $response = Http::request('GET', self::url('/headers'));

        Assert::same($response->status, 200);
        Assert::same($response->body, 'headers');
        Assert::same($response->header('x-custom'), 'a, b');
        Assert::same($response->header('content-length'), '7');
        Assert::same($response->headers['set-cookie'], ['first=1', 'second=2']);
    }

    public function streamsLargeBody(): void
    {
        $size = 10 * 1024 * 1024;

        $response = Http::request('GET', self::url('/large?size=' . $size));

        Assert::same($response->status, 200);
        Assert::same(\strlen($response->body), $size);
        Assert::same($response->header('content-length'), (string) $size);
    }

    public function answersHeadWithTheLengthOfTheGetBody(): void
    {
        $response = Http::request('HEAD', self::url('/hello'));

        Assert::same($response->status, 200);
        Assert::same($response->header('content-length'), '12');
        Assert::same($response->body, '');
    }

    public function streamsBodyOfUnknownLengthChunked(): void
    {
        $response = Http::request('GET', self::url('/generator'));

        Assert::same($response->status, 200);
        Assert::same($response->body, 'one,two');
        Assert::same($response->header('transfer-encoding'), 'chunked');
    }

    public function failureAfterTheHeadBreaksTheResponseAndKeepsServing(): void
    {
        try {
            $response = Http::request('GET', self::url('/partial'));
            Assert::fail(\sprintf('A broken response arrived whole: %d "%s".', $response->status, $response->body));
        } catch (\RuntimeException $e) {
            Assert::string($e->getMessage())->contains('/partial');
        }

        Assert::same(Http::request('GET', self::url('/hello'))->body, 'Hello, world');
    }

    public function returnsHandlerStatus(): void
    {
        Assert::same(Http::request('GET', self::url('/missing'))->status, 404);
        Assert::same(Http::request('GET', self::url('/status?code=204'))->status, 204);
    }

    public function answersHandlerFailureAndKeepsServing(): void
    {
        $failure = Http::request('GET', self::url('/fail'));
        $next = Http::request('GET', self::url('/hello'));

        Assert::same($failure->status, 500);
        Assert::string($failure->body)->contains('Failure while handling the request');
        Assert::same($next->body, 'Hello, world');
    }

    private static function url(string $path): string
    {
        return 'http://' . self::ADDRESS . $path;
    }
}
