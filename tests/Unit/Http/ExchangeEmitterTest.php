<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Unit\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Spiral\RapiraBridge\Http\Internal\ExchangeEmitter;
use Spiral\RapiraBridge\Tests\App\Support\ScriptedStream;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class ExchangeEmitterTest
{
    public function bufferedBodyGoesOutInOneWrite(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange))->emit(new Response(201, ['X-Test' => ['a', 'b']], 'created'));

        Assert::same($exchange->status, 201);
        Assert::same($exchange->headers, ['X-Test' => ['a', 'b']]);
        Assert::same($exchange->chunks, ['created']);
        Assert::true($exchange->isFinalized());
    }

    public function bodyIsReadFromTheStart(): void
    {
        $exchange = new FakeExchange();
        $body = Stream::create('whole body');
        $body->seek(6);

        (new ExchangeEmitter($exchange))->emit(new Response(200, [], $body));

        Assert::same($exchange->getBody(), 'whole body');
    }

    public function staleContentLengthIsDropped(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange))->emit(
            new Response(200, ['Content-Length' => '100', 'X-After' => 'kept'], 'short'),
        );

        Assert::same($exchange->headers, ['X-After' => ['kept']]);
        Assert::same($exchange->getBody(), 'short');
    }

    public function bodyOfExactlyTheBufferSizeGoesOutInOneWrite(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, [], 'abcd'));

        Assert::same($exchange->headers, []);
        Assert::same($exchange->chunks, ['abcd']);
    }

    public function nothingPastTheDeclaredLengthIsWritten(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(
            new Response(200, [], new ScriptedStream(['abcdefgh'], size: 6)),
        );

        Assert::same($exchange->headers, ['content-length' => ['6']]);
        Assert::same($exchange->chunks, ['abcd', 'ef']);
        Assert::true($exchange->isFinalized());
    }

    public function bodyOfUnknownSizeIsReadByTheBuffer(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, [], new ScriptedStream(['abcdef'])));

        Assert::same($exchange->chunks, ['abcd', 'ef']);
    }

    public function largeBodyIsStreamedWithItsLength(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, ['Content-Length' => '1'], 'abcdefghij'));

        Assert::same($exchange->headers, ['content-length' => ['10']]);
        Assert::same($exchange->chunks, ['abcd', 'efgh', 'ij']);
        Assert::true($exchange->isFinalized());
    }

    public function bodyEndingOnAFullReadCostsNoExtraWrite(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, [], 'abcdefgh'));

        Assert::same($exchange->chunks, ['abcd', 'efgh']);
        Assert::true($exchange->isFinalized());
    }

    public function bodyOfUnknownSizeIsStreamedWithoutALength(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange))->emit(new Response(200, [], new ScriptedStream(['one', '', 'two'])));

        Assert::same($exchange->headers, []);
        Assert::same($exchange->chunks, ['one', 'two']);
        Assert::true($exchange->isFinalized());
    }

    public function emptyStreamEndsTheResponse(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange))->emit(new Response(204, [], new ScriptedStream([])));

        Assert::same($exchange->status, 204);
        Assert::same($exchange->chunks, ['']);
        Assert::true($exchange->isFinalized());
    }

    public function unreadableBodyEndsTheResponseEmpty(): void
    {
        $exchange = new FakeExchange();
        $body = Stream::create('hidden');
        $body->detach();

        (new ExchangeEmitter($exchange))->emit(new Response(404, ['X-Test' => 'yes'], $body));

        Assert::same($exchange->status, 404);
        Assert::same($exchange->headers, ['X-Test' => ['yes']]);
        Assert::same($exchange->chunks, ['']);
        Assert::true($exchange->isFinalized());
    }

    public function failingBufferedBodyLeavesTheExchangeUntouched(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream([], new \RuntimeException('Broken body'), 10);

        try {
            (new ExchangeEmitter($exchange))->emit(new Response(200, [], $body));
        } catch (\RuntimeException) {
        }

        Assert::null($exchange->status);
        Assert::false($exchange->isFinalized());
    }

    public function failingFirstChunkLeavesTheExchangeUntouched(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream([], new \RuntimeException('Broken body'));

        try {
            (new ExchangeEmitter($exchange))->emit(new Response(200, [], $body));
        } catch (\RuntimeException) {
        }

        Assert::null($exchange->status);
        Assert::false($exchange->isFinalized());
    }

    public function failingBodyIsRethrown(): void
    {
        Expect::exception(\RuntimeException::class)->withMessage('Broken body');

        (new ExchangeEmitter(new FakeExchange()))->emit(
            new Response(200, [], new ScriptedStream(['head'], new \RuntimeException('Broken body'))),
        );
    }
}
