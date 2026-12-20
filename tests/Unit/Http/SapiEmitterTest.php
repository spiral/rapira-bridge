<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Unit\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Spiral\Http\Stream\GeneratorStream;
use Spiral\RapiraBridge\Http\Internal\SapiEmitter;
use Spiral\RapiraBridge\Tests\App\Support\RecordingSapi;
use Spiral\RapiraBridge\Tests\App\Support\ScriptedStream;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
final class SapiEmitterTest
{
    public function writesStatusHeadersAndBody(): void
    {
        $sapi = self::emit(new Response(201, [
            'X-Custom' => ['a', 'b'],
            'Set-Cookie' => ['first=1', 'second=2'],
            'Content-Type' => 'text/plain',
        ], 'created'));

        Assert::same($sapi->statuses, [201]);
        Assert::same($sapi->headers, [
            ['X-Custom: a', true],
            ['X-Custom: b', false],
            ['Set-Cookie: first=1', false],
            ['Set-Cookie: second=2', false],
            ['Content-Type: text/plain', true],
            ['Content-Length: 7', true],
        ]);
        Assert::same($sapi->chunks, ['created']);
    }

    public function setsTheStatusAfterTheHeaders(): void
    {
        $sapi = self::emit(new Response(202, ['Location' => '/jobs/1']));

        Assert::same($sapi->statuses, [202]);
        Assert::same($sapi->headersBeforeStatus, 2);
    }

    public function dropsTheDefaultContentTypeOfPhpWhenTheResponseHasNone(): void
    {
        Assert::false(self::emit(new Response(200, ['Content-Type' => 'text/plain']))->untyped);
        Assert::true(self::emit(new Response(204))->untyped);
    }

    public function resetRestoresTheDefaultContentType(): void
    {
        $sapi = new RecordingSapi();
        $emitter = new SapiEmitter(sapi: $sapi);
        $emitter->emit(new Response(204), 'GET');

        $emitter->reset();

        Assert::false($sapi->untyped);
    }

    public function smallBodyGoesOutInOneWriteWithItsOwnLength(): void
    {
        $sapi = self::emit(new Response(200, ['Content-Length' => '100', 'X-After' => 'kept'], 'short'));

        Assert::same($sapi->headers, [['X-After: kept', true], ['Content-Length: 5', true]]);
        Assert::same($sapi->chunks, ['short']);
    }

    public function bodyFillingTheBufferExactlyIsStillSmall(): void
    {
        $sapi = self::emit(new Response(200, [], 'exactly8'), bufferSize: 8);

        Assert::same($sapi->headers, [['Content-Length: 8', true]]);
        Assert::same($sapi->chunks, ['exactly8']);
    }

    public function largeBodyIsStreamedFromTheStartWithItsLength(): void
    {
        $body = Stream::create('whole body');
        $body->seek(6);

        $sapi = self::emit(new Response(200, [], $body), bufferSize: 3);

        Assert::same($sapi->headers, [['Content-Length: 10', true]]);
        Assert::same($sapi->chunks, ['who', 'le ', 'bod', 'y']);
    }

    public function bodyOfUnknownSizeIsStreamedWithoutLength(): void
    {
        $body = new GeneratorStream((static function (): \Generator {
            yield '';
            yield 'one,';
            yield 'two';
        })());

        $sapi = self::emit(new Response(200, [], $body));

        Assert::same($sapi->headers, []);
        Assert::same($sapi->chunks, ['one,', 'two']);
    }

    public function streamedBodyDeclaresItsOwnSizeOverTheDeclaredLength(): void
    {
        $sapi = self::emit(new Response(200, ['Content-Length' => '4'], 'whole body'), bufferSize: 3);

        Assert::same($sapi->headers, [['Content-Length: 10', true]]);
        Assert::same($sapi->chunks, ['who', 'le ', 'bod', 'y']);
    }

    public function bodyOfUnknownSizeKeepsTheDeclaredLength(): void
    {
        $body = new ScriptedStream(['abcdef', 'ghij'], ignoreLength: true);

        $sapi = self::emit(new Response(200, ['Content-Length' => '8'], $body), bufferSize: 4);

        Assert::same($sapi->headers, [['Content-Length: 8', true]]);
        Assert::same($sapi->chunks, ['abcdef', 'gh']);
    }

    public function bodyOfUnknownSizeDeclaredEmptyIsNotRead(): void
    {
        $body = new ScriptedStream([], new \RuntimeException('The body was read.'));

        $sapi = self::emit(new Response(200, ['Content-Length' => '0'], $body));

        Assert::same($sapi->headers, [['Content-Length: 0', true]]);
        Assert::same($sapi->chunks, []);
    }

    public function overdeliveringStreamIsCutAtTheDeclaredLength(): void
    {
        $body = new ScriptedStream(['abcdefgh', 'ijkl'], size: 6, ignoreLength: true);

        $sapi = self::emit(new Response(200, [], $body), bufferSize: 4);

        Assert::same($sapi->headers, [['Content-Length: 6', true]]);
        Assert::same($sapi->chunks, ['abcdef']);
    }

    public function nothingPastTheDeclaredLengthIsWritten(): void
    {
        $sapi = self::emit(new Response(200, [], new ScriptedStream(['abcdefgh'], size: 6)), bufferSize: 4);

        Assert::same($sapi->headers, [['Content-Length: 6', true]]);
        Assert::same($sapi->chunks, ['abcd', 'ef']);
    }

    public function emptyBodyOfUnknownSizeWritesNothing(): void
    {
        $body = new GeneratorStream((static function (): \Generator {
            yield from [];
        })());

        $sapi = self::emit(new Response(200, [], $body));

        Assert::same($sapi->statuses, [200]);
        Assert::same($sapi->chunks, []);
    }

    public function headResponseDeclaresTheLengthOfTheBodyItDrops(): void
    {
        $sapi = self::emit(new Response(200, ['X-Test' => 'yes'], 'Hello, world'), 'HEAD');

        Assert::same($sapi->headers, [['X-Test: yes', true], ['Content-Length: 12', true]]);
        Assert::same($sapi->chunks, []);
    }

    #[DataSet([''], 'empty body')]
    #[DataSet([null], 'body of unknown size')]
    public function headResponseKeepsTheDeclaredLength(?string $contents): void
    {
        $body = $contents === null ? new ScriptedStream(['Hello, world']) : Stream::create($contents);

        $sapi = self::emit(new Response(200, ['Content-Length' => '12'], $body), 'HEAD');

        Assert::same($sapi->headers, [['Content-Length: 12', true]]);
        Assert::same($sapi->chunks, []);
    }

    public function headResponseOfUnreadableBodyKeepsTheDeclaredLength(): void
    {
        $body = Stream::create('hidden');
        $body->detach();

        $sapi = self::emit(new Response(200, ['Content-Length' => '12'], $body), 'HEAD');

        Assert::same($sapi->headers, [['Content-Length: 12', true]]);
    }

    #[DataSet(['-12'], 'negative')]
    #[DataSet(['twelve'], 'not a number')]
    public function headResponseDropsInvalidDeclaredLength(string $declared): void
    {
        $sapi = self::emit(new Response(200, ['Content-Length' => $declared]), 'HEAD');

        Assert::same($sapi->headers, []);
    }

    public function headResponseDropsDeclaredLengthWithTrailingNewline(): void
    {
        // A PSR-7 implementation refuses such a value, so the response hands it out past the validation.
        $response = new class(200) extends Response {
            public function getHeaders(): array
            {
                return ['Content-Length' => ["12\n"]];
            }
        };

        $sapi = self::emit($response, 'HEAD');

        Assert::same($sapi->headers, []);
    }

    #[DataSet([204])]
    #[DataSet([304])]
    public function headResponseOfBodilessStatusDeclaresNoLength(int $status): void
    {
        $sapi = self::emit(new Response($status, ['Content-Length' => '5'], 'dropped'), 'HEAD');

        Assert::same($sapi->statuses, [$status]);
        Assert::same($sapi->headers, []);
        Assert::same($sapi->chunks, []);
    }

    public function lowercaseHeadIsAnotherMethod(): void
    {
        $sapi = self::emit(new Response(200, [], 'body'), 'head');

        Assert::same($sapi->headers, [['Content-Length: 4', true]]);
        Assert::same($sapi->chunks, ['body']);
    }

    #[DataSet([204])]
    #[DataSet([304])]
    public function bodilessStatusDropsTheBody(int $status): void
    {
        $sapi = self::emit(new Response($status, [], 'dropped'));

        Assert::same($sapi->statuses, [$status]);
        Assert::same($sapi->chunks, []);
    }

    public function unreadableBodyLeavesTheResponseEmpty(): void
    {
        $body = Stream::create('hidden');
        $body->detach();

        $sapi = self::emit(new Response(404, ['X-Test' => 'yes'], $body));

        Assert::same($sapi->statuses, [404]);
        Assert::same($sapi->headers, [['X-Test: yes', true]]);
        Assert::same($sapi->chunks, []);
    }

    #[DataSet([5], 'small body')]
    #[DataSet([8, ['abc']], 'body filling the buffer, failing after its first read')]
    #[DataSet([100], 'large body')]
    #[DataSet([null], 'body of unknown size')]
    public function bodyFailingBeforeTheHeadLeavesNothingBehind(?int $size, array $chunks = []): void
    {
        $sapi = new RecordingSapi();
        $emitter = new SapiEmitter(8, $sapi);
        $body = new ScriptedStream($chunks, new \RuntimeException('Failure while rendering the body'), $size);

        try {
            $emitter->emit(new Response(200, ['X-Test' => 'yes'], $body), 'GET');
            Assert::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'Failure while rendering the body');
        }

        Assert::same($sapi->statuses, []);
        Assert::same($sapi->headers, []);
        Assert::same($sapi->chunks, []);
        // Whatever the failed response set must not stick to the one that replaces it.
        Assert::same($sapi->clears, 1);
        // What the buffers hold would send the head ahead of the error response.
        Assert::same($sapi->bufferCloses, 0);
        Assert::false($emitter->isCommitted());
    }

    public function bodyFailingAfterItsFirstChunkLeavesTheResponseCommitted(): void
    {
        $sapi = new RecordingSapi();
        $emitter = new SapiEmitter(8, $sapi);
        $body = new ScriptedStream(['partial'], new \RuntimeException('Failure after the head went out'));

        try {
            $emitter->emit(new Response(200, [], $body), 'GET');
            Assert::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'Failure after the head went out');
        }

        Assert::same($sapi->statuses, [200]);
        Assert::same($sapi->chunks, ['partial']);
        // Once the head is out, `header_remove()` only warns.
        Assert::same($sapi->clears, 0);
        Assert::true($emitter->isCommitted());
    }

    #[DataSet([false, [500]], 'head not sent')]
    #[DataSet([true, []], 'head already sent')]
    public function failSetsBareServerErrorWhileItCan(bool $sent, array $statuses): void
    {
        $sapi = new RecordingSapi($sent);

        (new SapiEmitter(sapi: $sapi))->fail();

        Assert::same($sapi->statuses, $statuses);
    }

    #[DataSet(['GET', 200, 'body'], 'body')]
    #[DataSet(['HEAD', 200, 'body'], 'head response')]
    #[DataSet(['GET', 204, ''], 'bodiless status')]
    public function closesTheOutputBuffersOnceTheHeadIsSet(string $method, int $status, string $body): void
    {
        $sapi = self::emit(new Response($status, [], $body), $method);

        Assert::same($sapi->bufferCloses, 1);
        // Closing them sends what they hold, which would otherwise commit the head before the status is set.
        Assert::same($sapi->statusesBeforeClose, 1);
    }

    public function headSentAheadOfTheResponseIsRefused(): void
    {
        $sapi = new RecordingSapi(sent: true);
        $emitter = new SapiEmitter(8, $sapi);

        try {
            $emitter->emit(new Response(200, ['X-Test' => 'yes'], 'body'), 'GET');
            Assert::fail('A response was emitted past the head.');
        } catch (\RuntimeException $e) {
            Assert::same(
                $e->getMessage(),
                'Unable to emit the response: output printed ahead of it has already sent the head.',
            );
        }

        Assert::same($sapi->statuses, []);
        Assert::same($sapi->headers, []);
        Assert::same($sapi->chunks, []);
        Assert::same($sapi->clears, 0);
    }

    public function interimStatusIsRefusedBeforeAnythingIsWritten(): void
    {
        $sapi = new RecordingSapi();

        try {
            (new SapiEmitter(sapi: $sapi))->emit(new Response(103, [], 'early'), 'GET');
            Assert::fail('An interim status was accepted.');
        } catch (\UnexpectedValueException $e) {
            Assert::same($e->getMessage(), 'An interim status 103 cannot answer a request.');
        }

        Assert::same($sapi->statuses, []);
    }

    public function bufferSizeMustBePositive(): void
    {
        Expect::exception(\InvalidArgumentException::class);

        new SapiEmitter(bufferSize: 0);
    }

    /**
     * @param positive-int $bufferSize
     */
    private static function emit(ResponseInterface $response, string $method = 'GET', int $bufferSize = 8): RecordingSapi
    {
        $sapi = new RecordingSapi();
        (new SapiEmitter($bufferSize, $sapi))->emit($response, $method);

        return $sapi;
    }
}
