<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Unit\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Spiral\Http\Stream\GeneratorStream;
use Spiral\RapiraBridge\Http\Internal\SapiEmitter;
use Spiral\RapiraBridge\Tests\App\Support\ScriptedStream;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
final class SapiEmitterTest
{
    private ?int $status = null;

    /** How many headers were set when the status was. */
    private ?int $headersBeforeStatus = null;

    /** @var list<array{string, bool}> */
    private array $headers = [];

    public function writesStatusHeadersAndBody(): void
    {
        $output = $this->emit(new Response(201, [
            'X-Custom' => ['a', 'b'],
            'Set-Cookie' => ['first=1', 'second=2'],
            'Content-Type' => 'text/plain',
        ], 'created'));

        Assert::same($this->status, 201);
        Assert::same($this->headers, [
            ['X-Custom: a', true],
            ['X-Custom: b', false],
            ['Set-Cookie: first=1', false],
            ['Set-Cookie: second=2', false],
            ['Content-Type: text/plain', true],
        ]);
        Assert::same($output, 'created');
    }

    public function setsTheStatusAfterTheHeaders(): void
    {
        $this->emit(new Response(202, ['Location' => '/jobs/1']));

        Assert::same($this->status, 202);
        Assert::same($this->headersBeforeStatus, 1);
    }

    public function dropsTheDefaultContentTypeOfPhpWhenTheResponseHasNone(): void
    {
        // Other tests emit untyped responses too, so the setting starts from a known value.
        $default = \ini_set('default_mimetype', 'text/html');
        try {
            $this->emit(new Response(200, ['Content-Type' => 'text/plain']));
            Assert::same(\ini_get('default_mimetype'), 'text/html');

            $this->emit(new Response(204));
            Assert::same(\ini_get('default_mimetype'), '');
        } finally {
            \ini_set('default_mimetype', (string) $default);
        }
    }

    public function leavesTheLengthToTheHost(): void
    {
        $output = $this->emit(new Response(200, ['Content-Length' => '100', 'X-After' => 'kept'], 'short'));

        Assert::same($this->headers, [['X-After: kept', true]]);
        Assert::same($output, 'short');
    }

    public function readsTheBodyFromTheStartInChunks(): void
    {
        $body = Stream::create('whole body');
        $body->seek(6);

        $output = $this->emit(new Response(200, [], $body), bufferSize: 3);

        Assert::same($output, 'whole body');
    }

    public function headResponseDeclaresTheLengthOfTheBodyItDrops(): void
    {
        $output = $this->emit(new Response(200, ['X-Test' => 'yes'], 'Hello, world'), 'HEAD');

        Assert::same($this->headers, [['X-Test: yes', true], ['Content-Length: 12', true]]);
        Assert::same($output, '');
    }

    #[DataSet([''], 'empty body')]
    #[DataSet([null], 'body of unknown size')]
    public function headResponseKeepsTheDeclaredLength(?string $contents): void
    {
        $body = $contents === null ? new ScriptedStream(['Hello, world']) : Stream::create($contents);

        $output = $this->emit(new Response(200, ['Content-Length' => '12'], $body), 'HEAD');

        Assert::same($this->headers, [['Content-Length: 12', true]]);
        Assert::same($output, '');
    }

    public function headResponseOfUnreadableBodyKeepsTheDeclaredLength(): void
    {
        $body = Stream::create('hidden');
        $body->detach();

        $this->emit(new Response(200, ['Content-Length' => '12'], $body), 'HEAD');

        Assert::same($this->headers, [['Content-Length: 12', true]]);
    }

    #[DataSet(['-12'], 'negative')]
    #[DataSet(['twelve'], 'not a number')]
    public function headResponseDropsInvalidDeclaredLength(string $declared): void
    {
        $this->emit(new Response(200, ['Content-Length' => $declared]), 'HEAD');

        Assert::same($this->headers, []);
    }

    public function lowercaseHeadIsAnotherMethod(): void
    {
        $output = $this->emit(new Response(200, [], 'body'), 'head');

        Assert::same($this->headers, []);
        Assert::same($output, 'body');
    }

    #[DataSet([204])]
    #[DataSet([304])]
    public function bodilessStatusDropsTheBody(int $status): void
    {
        $output = $this->emit(new Response($status, [], 'dropped'));

        Assert::same($this->status, $status);
        Assert::same($output, '');
    }

    public function unreadableBodyLeavesTheResponseEmpty(): void
    {
        $body = Stream::create('hidden');
        $body->detach();

        $output = $this->emit(new Response(404, ['X-Test' => 'yes'], $body));

        Assert::same($this->status, 404);
        Assert::same($this->headers, [['X-Test: yes', true]]);
        Assert::same($output, '');
    }

    public function failingBodyLeavesNothingBehind(): void
    {
        $body = new ScriptedStream(['partial'], new \RuntimeException('Failure while rendering the body'));
        $level = \ob_get_level();

        try {
            $this->emit(new Response(200, ['X-Test' => 'yes'], $body));
            Assert::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'Failure while rendering the body');
        }

        Assert::same(\ob_get_level(), $level);
        Assert::null($this->status);
        Assert::same($this->headers, []);
    }

    #[DataSet([false, 1], 'head not sent')]
    #[DataSet([true, 0], 'head already sent')]
    public function failingHeaderLeavesNothingBehind(bool $headersSent, int $clears): void
    {
        $cleared = 0;
        $emitter = new SapiEmitter(
            header: static function (string $header): void {
                $header === 'X-Bad: value' and throw new \ErrorException('Header may not contain more than a single header');
            },
            clearHeaders: static function () use (&$cleared): void {
                ++$cleared;
            },
            headersSent: static fn(): bool => $headersSent,
        );
        $level = \ob_get_level();

        \ob_start();
        try {
            $emitter->emit(new Response(200, ['X-Good' => 'yes', 'X-Bad' => 'value'], 'body'), 'GET');
            Assert::fail('The failure was swallowed.');
        } catch (\ErrorException) {
            Assert::same(\ob_get_level(), $level + 1);
            Assert::same(\ob_get_contents(), '');
        } finally {
            \ob_end_clean();
        }

        // The header set before the failure must not stick to the error response; once the head is out, it cannot go.
        Assert::same($cleared, $clears);
    }

    #[DataSet([false, [500]], 'head not sent')]
    #[DataSet([true, []], 'head already sent')]
    public function failSetsBareServerErrorWhileItCan(bool $headersSent, array $statuses): void
    {
        $set = [];
        $emitter = new SapiEmitter(
            status: static function (int $status) use (&$set): void {
                $set[] = $status;
            },
            headersSent: static fn(): bool => $headersSent,
        );

        $emitter->fail();

        Assert::same($set, $statuses);
    }

    #[DataSet([204])]
    #[DataSet([304])]
    public function headResponseOfBodilessStatusDeclaresNoLength(int $status): void
    {
        $output = $this->emit(new Response($status, ['Content-Length' => '5'], 'dropped'), 'HEAD');

        Assert::same($this->status, $status);
        Assert::same($this->headers, []);
        Assert::same($output, '');
    }

    public function bodyOutputLeftInABufferIsKeptWithoutItsHandler(): void
    {
        $body = new GeneratorStream((static function (): \Generator {
            yield 'one,';
            // A handler that ran would show in the output.
            \ob_start(static fn(string $buffer): string => \strtoupper($buffer));
            yield 'two';
        })());

        $output = $this->emit(new Response(200, [], $body));

        Assert::same($output, 'one,two');
    }

    public function bodyThatClosedTheBufferOfTheEmitterClosesNoOther(): void
    {
        $body = new GeneratorStream((static function (): \Generator {
            \ob_end_clean();
            yield 'late';
        })());

        // The helper checks the buffer level it emitted at.
        $output = $this->emit(new Response(200, [], $body));

        Assert::same($output, 'late');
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

        $this->emit($response, 'HEAD');

        Assert::same($this->headers, []);
    }

    public function interimStatusIsRefusedBeforeAnythingIsWritten(): void
    {
        try {
            $this->emit(new Response(103, [], 'early'));
            Assert::fail('An interim status was accepted.');
        } catch (\UnexpectedValueException $e) {
            Assert::same($e->getMessage(), 'An interim status 103 cannot answer a request.');
        }

        Assert::null($this->status);
    }

    public function bufferSizeMustBePositive(): void
    {
        Expect::exception(\InvalidArgumentException::class);

        new SapiEmitter(bufferSize: 0);
    }

    /**
     * @param positive-int $bufferSize
     *
     * @return string What the emitter printed, taken past its own buffer.
     */
    private function emit(ResponseInterface $response, string $method = 'GET', int $bufferSize = 8): string
    {
        // One instance runs every test of the class.
        $this->status = null;
        $this->headersBeforeStatus = null;
        $this->headers = [];
        $emitter = new SapiEmitter(
            $bufferSize,
            function (int $status): void {
                $this->status = $status;
                $this->headersBeforeStatus = \count($this->headers);
            },
            function (string $header, bool $replace): void {
                $this->headers[] = [$header, $replace];
            },
        );

        \ob_start();
        $level = \ob_get_level();
        try {
            $emitter->emit($response, $method);
            // Whatever the emitter buffered must have reached the level it started at.
            Assert::same(\ob_get_level(), $level);
        } finally {
            $output = (string) \ob_get_clean();
        }

        return $output;
    }
}
