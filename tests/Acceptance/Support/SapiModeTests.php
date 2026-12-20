<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance\Support;

use Testo\Assert;
use Testo\Skip;

/**
 * What the application answers in the modes that pass the request through the SAPI: classic and worker.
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

    public function sendsNoContentTypeTheResponseLacks(): void
    {
        $response = Http::request('GET', self::url('/untyped'));

        Assert::same($response->body, 'untyped');
        Assert::null($response->header('content-type'));
        Assert::same(Http::request('GET', self::url('/hello'))->header('content-type'), 'text/html; charset=UTF-8');
    }

    public function sendsNoContentTypeForBodilessResponseWithoutOne(): void
    {
        $response = Http::request('GET', self::url('/empty'));

        Assert::same($response->status, 204);
        Assert::null($response->header('content-type'));
    }

    public function dropsOutputLeftInBuffer(): void
    {
        $response = Http::request('GET', self::url('/buffered'));

        Assert::same($response->status, 200);
        Assert::same($response->header('x-kept'), 'yes');
        Assert::same($response->header('content-length'), '4');
        Assert::same($response->body, 'body');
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

    public function replacesBodyThatFailsBeforeTheHeadWithTheErrorResponse(): void
    {
        $response = Http::request('GET', self::url('/broken-body'));

        Assert::same($response->status, 500);
        Assert::string($response->body)->contains('Failure while rendering the body');
    }

    #[Skip('rapira 0.11 holds the SAPI response until the handler returns: rapira-rs/rapira#428')]
    public function streamsBodyAsItIsWritten(): void
    {
        $response = Http::request('GET', self::url('/slow'));

        Assert::same($response->body, 'first,second');
        // The second chunk comes a second after the first.
        Assert::true($response->firstByte < 0.5);
    }

    #[Skip('rapira 0.11 holds the SAPI response until the handler returns: rapira-rs/rapira#428')]
    public function failureAfterTheBodyStartedCutsTheResponseAndKeepsServing(): void
    {
        $response = Http::request('GET', self::url('/partial'));

        // The head went out with the first chunk, ahead of the failure: no length could be declared.
        Assert::same($response->status, 200);
        Assert::null($response->header('content-length'));
        Assert::same($response->header('transfer-encoding'), 'chunked');
        Assert::same($response->body, 'partial');
        Assert::same(Http::request('GET', self::url('/hello'))->body, 'Hello, world');
    }

    private static function url(string $path): string
    {
        return 'http://' . self::ADDRESS . $path;
    }
}
