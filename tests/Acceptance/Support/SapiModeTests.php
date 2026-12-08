<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance\Support;

use Testo\Assert;

/**
 * What the application answers in the modes that pass the request through the SAPI: classic and worker.
 *
 * The host holds the whole response and computes its length itself, so a body that fails while it renders is
 * still replaced with an error response.
 */
trait SapiModeTests
{
    public function processRunsInTheMode(): void
    {
        $response = Http::request('GET', self::url('/mode'));

        Assert::same($response->status, 200);
        Assert::same($response->body, self::MODE);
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

    public function keepsTheStatusOfResponseWithLocation(): void
    {
        $get = Http::request('GET', self::url('/accepted'));
        $post = Http::request('POST', self::url('/accepted'));

        Assert::same($get->status, 202);
        Assert::same($get->header('location'), '/jobs/1');
        Assert::same($get->body, 'queued');
        Assert::same($post->status, 202);
    }

    public function keepsOutputPrintedOutsideTheResponseOutOfIt(): void
    {
        $response = Http::request('GET', self::url('/stray'));

        Assert::same($response->status, 201);
        Assert::same($response->header('x-probe'), 'kept');
        Assert::same($response->body, 'clean');
    }

    public function keepsHeadersOfBufferHandlersOutOfTheResponse(): void
    {
        $response = Http::request('GET', self::url('/stray?gzip=1'), headers: ['Accept-Encoding: gzip']);

        Assert::same($response->status, 201);
        Assert::null($response->header('content-encoding'));
        Assert::same($response->body, 'clean');
    }

    public function sendsNoContentTypeTheResponseLacks(): void
    {
        $response = Http::request('GET', self::url('/untyped'));

        Assert::same($response->body, 'untyped');
        Assert::null($response->header('content-type'));
        Assert::same(Http::request('GET', self::url('/hello'))->header('content-type'), 'text/html; charset=UTF-8');
    }

    public function writesLargeBody(): void
    {
        $size = 10 * 1024 * 1024;

        $response = Http::request('GET', self::url('/large?size=' . $size));

        Assert::same($response->status, 200);
        Assert::same(\strlen($response->body), $size);
        Assert::same($response->header('content-length'), (string) $size);
    }

    public function writesBodyOfUnknownLength(): void
    {
        $response = Http::request('GET', self::url('/generator'));

        Assert::same($response->status, 200);
        Assert::same($response->body, 'one,two');
    }

    public function answersHeadWithTheLengthOfTheGetBody(): void
    {
        $response = Http::request('HEAD', self::url('/hello'));

        Assert::same($response->status, 200);
        Assert::same($response->header('content-length'), '12');
        Assert::same($response->body, '');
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

    public function replacesPartlyRenderedBodyWithTheErrorResponse(): void
    {
        $response = Http::request('GET', self::url('/partial'));

        Assert::same($response->status, 500);
        Assert::string($response->body)->contains('Failure after the head went out');
        Assert::same(Http::request('GET', self::url('/hello'))->body, 'Hello, world');
    }

    private static function url(string $path): string
    {
        return 'http://' . self::ADDRESS . $path;
    }
}
