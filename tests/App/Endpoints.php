<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Spiral\Http\Stream\GeneratorStream;
use Spiral\RapiraBridge\Tests\App\Support\ScriptedStream;

use function Rapira\get_mode;

/**
 * The routes the tests reach the application through.
 */
final class Endpoints implements RequestHandlerInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();

        return match ($request->getUri()->getPath()) {
            '/' => $this->text('OK'),
            '/hello' => $this->text('Hello, ' . (string) ($query['name'] ?? 'world')),
            '/mode' => $this->text(get_mode()->name),
            '/echo' => $this->echo($request),
            '/headers' => $this->text('headers')
                ->withHeader('X-Custom', ['a', 'b'])
                ->withAddedHeader('Set-Cookie', 'first=1')
                ->withAddedHeader('Set-Cookie', 'second=2')
                ->withHeader('Content-Length', '1000'),
            '/status' => $this->text('', (int) ($query['code'] ?? 200)),
            '/stray' => $this->stray($query),
            '/untyped' => $this->text('untyped')->withoutHeader('Content-Type'),
            '/accepted' => $this->text('queued', 202)->withHeader('Location', '/jobs/1'),
            '/large' => $this->text(\str_repeat('x', (int) ($query['size'] ?? 0))),
            '/generator' => $this->responses->createResponse()->withBody(new GeneratorStream((static function (): \Generator {
                yield 'one,';
                yield 'two';
            })())),
            '/fail' => throw new \RuntimeException('Failure while handling the request'),
            '/broken-body' => $this->responses->createResponse()->withBody(
                new ScriptedStream([], new \RuntimeException('Failure while rendering the body'), 10),
            ),
            '/partial' => $this->responses->createResponse()->withBody(
                new ScriptedStream(['partial'], new \RuntimeException('Failure after the head went out')),
            ),
            default => $this->text('Not found', 404),
        };
    }

    private function echo(ServerRequestInterface $request): ResponseInterface
    {
        $files = \array_map(
            static fn(UploadedFileInterface $file): array => [
                'name' => $file->getClientFilename(),
                'size' => $file->getSize(),
                'content' => (string) $file->getStream(),
            ],
            \array_filter($request->getUploadedFiles(), static fn(mixed $file): bool => $file instanceof UploadedFileInterface),
        );

        $response = $this->text(\json_encode([
            'method' => $request->getMethod(),
            'uri' => (string) $request->getUri(),
            'protocol' => $request->getProtocolVersion(),
            'query' => $request->getQueryParams(),
            'cookies' => $request->getCookieParams(),
            'parsed' => $request->getParsedBody(),
            'body' => (string) $request->getBody(),
            'files' => $files,
            'header' => $request->getHeaderLine('X-Probe'),
            'remote' => $request->getServerParams()['REMOTE_ADDR'] ?? null,
        ], \JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Prints past the response, as a debug `echo` in a middleware would: `stray`, or `size` bytes. With `nested`
     * also into a buffer it leaves open, with `gzip` into an `ob_gzhandler` buffer it leaves open; with `close`
     * it closes the buffer it printed into.
     */
    private function stray(array $query): ResponseInterface
    {
        echo isset($query['size']) ? \str_repeat('x', (int) $query['size']) : 'stray';
        if (isset($query['nested'])) {
            \ob_start();
            echo 'inner';
        }
        if (isset($query['gzip'])) {
            \ob_start('ob_gzhandler');
            echo 'compressed';
        }
        isset($query['close']) and \ob_end_clean();

        return $this->text('clean', 201)->withHeader('X-Probe', 'kept');
    }

    private function text(string $body, int $status = 200): ResponseInterface
    {
        $response = $this->responses->createResponse($status);
        $response->getBody()->write($body);

        return $response;
    }
}
