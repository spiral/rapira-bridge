<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Spiral\Boot\Environment\AppEnvironment;
use Spiral\Exceptions\ExceptionHandlerInterface;
use Spiral\Exceptions\Verbosity;

/**
 * Reports a failure to the exception handler and answers it with `500`, with the error details outside
 * the production environment.
 *
 * @internal
 */
final readonly class ErrorResponder
{
    public function __construct(
        private ExceptionHandlerInterface $errorHandler,
        private ResponseFactoryInterface $responseFactory,
        private AppEnvironment $environment,
    ) {}

    public function report(\Throwable $e): void
    {
        $this->errorHandler->report($e);
    }

    public function respond(\Throwable $e): ResponseInterface
    {
        $this->errorHandler->report($e);

        $response = $this->responseFactory->createResponse(500);
        if ($this->environment->isProduction()) {
            return $response;
        }

        try {
            $details = $this->errorHandler->render($e, Verbosity::VERBOSE);
        } catch (\Throwable) {
            // A failing renderer must not take the worker down with the error it was rendering.
            return $response;
        }

        $response->getBody()->write($details);

        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}
