<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Grpc;

use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\UnaryCall;

/**
 * Answers the unary gRPC calls of a Rapira `grpc` pool. Bind an implementation in the container.
 *
 * The handler owns method routing and protobuf decoding: the call carries the method name in its context and
 * the request as binary protobuf. It answers with `respond()` or `fail()` before returning. A thrown
 * {@see GrpcException} fails the call with its status; any other throwable is reported and fails it
 * with `INTERNAL`. The application is finalized after every call.
 *
 * @api
 */
interface UnaryCallHandlerInterface
{
    public function handle(UnaryCall $call): void;
}
