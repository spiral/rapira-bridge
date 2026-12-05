<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Unit\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Spiral\Http\Stream\GeneratorStream;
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

    public function bufferSizeMustBePositive(): void
    {
        Expect::exception(\InvalidArgumentException::class);

        new ExchangeEmitter(new FakeExchange(), bufferSize: 0);
    }

    public function headResponseDeclaresTheLengthOfTheBodyItDrops(): void
    {
        $exchange = FakeExchange::for('/', method: 'HEAD');

        (new ExchangeEmitter($exchange))->emit(new Response(200, ['X-Test' => 'yes'], 'Hello, world'));

        Assert::same($exchange->headers, ['X-Test' => ['yes'], 'content-length' => ['12']]);
        Assert::same($exchange->chunks, ['']);
        Assert::true($exchange->isFinalized());
    }

    public function headResponseOfALargeBodyIsNotRead(): void
    {
        $exchange = FakeExchange::for('/', method: 'HEAD');
        $body = new ScriptedStream([], new \RuntimeException('The body was read.'), 100);

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, [], $body));

        Assert::same($exchange->headers, ['content-length' => ['100']]);
        Assert::same($exchange->chunks, ['']);
    }

    public function lowercaseHeadIsAnotherMethod(): void
    {
        $exchange = FakeExchange::for('/', method: 'head');

        (new ExchangeEmitter($exchange))->emit(new Response(200, [], 'body'));

        Assert::same($exchange->headers, []);
        Assert::same($exchange->chunks, ['body']);
    }

    public function noContentBodyIsNotRead(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream([], new \RuntimeException('The body was read.'));

        (new ExchangeEmitter($exchange))->emit(new Response(204, [], $body));

        Assert::same($exchange->status, 204);
        Assert::same($exchange->chunks, ['']);
    }

    public function interimStatusIsRefusedBeforeAnythingIsWritten(): void
    {
        $exchange = new FakeExchange();
        $emitter = new ExchangeEmitter($exchange);

        try {
            $emitter->emit(new Response(103));
            Assert::fail('An interim status was accepted.');
        } catch (\UnexpectedValueException $e) {
            Assert::same($e->getMessage(), 'An interim status 103 cannot answer a request.');
        }

        Assert::null($exchange->status);
        Assert::false($emitter->isCommitted());
    }

    public function switchingProtocolsIsAFinalStatus(): void
    {
        $exchange = new FakeExchange();

        (new ExchangeEmitter($exchange))->emit(new Response(101));

        Assert::same($exchange->status, 101);
    }

    public function emitterKnowsWhenTheHeadIsOut(): void
    {
        $failsFirst = new ExchangeEmitter(new FakeExchange());
        $failsLater = new ExchangeEmitter(new FakeExchange());

        Assert::false($failsFirst->isCommitted());
        try {
            $failsFirst->emit(new Response(200, [], new ScriptedStream([], new \RuntimeException('Broken body'))));
        } catch (\RuntimeException) {
        }
        try {
            $failsLater->emit(new Response(200, [], new ScriptedStream(['head'], new \RuntimeException('Broken body'))));
        } catch (\RuntimeException) {
        }

        Assert::false($failsFirst->isCommitted());
        Assert::true($failsLater->isCommitted());
    }

    public function emptyBodilessResponseKeepsTheDeclaredLength(): void
    {
        $head = FakeExchange::for('/', method: 'HEAD');
        $notModified = new FakeExchange();
        $unreadable = Stream::create('');
        $unreadable->detach();

        (new ExchangeEmitter($head))->emit(new Response(200, ['Content-Length' => '1234']));
        (new ExchangeEmitter($notModified))->emit(new Response(304, ['Content-Length' => '99'], $unreadable));

        Assert::same($head->headers, ['content-length' => ['1234']]);
        Assert::same($notModified->status, 304);
        Assert::same($notModified->headers, ['content-length' => ['99']]);
        Assert::same($notModified->chunks, ['']);
    }

    public function invalidDeclaredLengthIsIgnored(): void
    {
        foreach (['invalid', 'x12', '12x', ['5', '5']] as $declared) {
            $exchange = new FakeExchange();

            (new ExchangeEmitter($exchange))->emit(new Response(304, ['Content-Length' => $declared]));

            Assert::same($exchange->headers, [], \json_encode($declared));
        }
    }

    public function overreadStreamCountsAsEmpty(): void
    {
        $exchange = FakeExchange::for('/', method: 'HEAD');
        $body = new ScriptedStream(['abc'], size: 2);
        $body->read(3);

        (new ExchangeEmitter($exchange))->emit(new Response(200, ['Content-Length' => '7'], $body));

        Assert::same($exchange->headers, ['content-length' => ['7']]);
    }

    public function bodyOfUnknownSizeKeepsTheDeclaredLength(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream(['abcdef', 'ghij'], ignoreLength: true);

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, ['Content-Length' => '8'], $body));

        Assert::same($exchange->headers, ['content-length' => ['8']]);
        Assert::same($exchange->chunks, ['abcdef', 'gh']);
        Assert::true($exchange->isFinalized());
    }

    public function bodyOfUnknownSizeDeclaredEmptyIsNotRead(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream([], new \RuntimeException('The body was read.'));

        (new ExchangeEmitter($exchange))->emit(new Response(200, ['Content-Length' => '0'], $body));

        Assert::same($exchange->headers, ['content-length' => ['0']]);
        Assert::same($exchange->chunks, ['']);
    }

    public function overdeliveringStreamIsCutAtTheDeclaredLength(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream(['abcdefgh', 'ijkl'], size: 6, ignoreLength: true);

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, [], $body));

        Assert::same($exchange->headers, ['content-length' => ['6']]);
        Assert::same($exchange->chunks, ['abcdef']);
    }

    public function partlyReadStreamDeclaresWhatIsLeft(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream(['abc', 'defgh'], size: 8);
        $body->read(3);

        (new ExchangeEmitter($exchange, bufferSize: 4))->emit(new Response(200, [], $body));

        Assert::same($exchange->headers, ['content-length' => ['5']]);
        Assert::same($exchange->chunks, ['defg', 'h']);
    }

    public function streamOfUnknownPositionDeclaresNoLength(): void
    {
        $exchange = new FakeExchange();
        $body = new ScriptedStream(['ab'], size: 8, tellFails: true);

        (new ExchangeEmitter($exchange))->emit(new Response(200, [], $body));

        Assert::same($exchange->headers, []);
        Assert::same($exchange->getBody(), 'ab');
    }

    public function generatorBodyIsStreamed(): void
    {
        $exchange = new FakeExchange();
        $body = new GeneratorStream((static function (): \Generator {
            yield 'one';
            yield 'two';
        })());

        (new ExchangeEmitter($exchange))->emit(new Response(200, [], $body));

        Assert::same($exchange->headers, []);
        Assert::same($exchange->getBody(), 'onetwo');
        Assert::true($exchange->isFinalized());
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
