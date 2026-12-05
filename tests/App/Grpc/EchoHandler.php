<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Grpc;

use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\Status;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\UnaryCall;
use Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface;

/**
 * Echoes `rapira.test.EchoMessage` (see `echo.proto`), whose value picks a failure to act out. The message
 * has one short string field, so it is read without a protobuf library.
 */
final class EchoHandler implements UnaryCallHandlerInterface
{
    public function handle(UnaryCall $call): void
    {
        $metadata = $call->getResponseMetadata();
        $metadata->addHeader('x-handled-by', 'spiral');
        $metadata->addTrailer('x-request-id', $call->getContext()->metadata->values('x-request-id')[0] ?? 'none');

        match (\substr($call->getMessage(), 2)) {
            'reject' => throw new GrpcException(StatusCode::InvalidArgument, 'Rejected.'),
            'bad-details' => throw new GrpcException(StatusCode::NotFound, 'Not found.', ['not a detail']),
            'answer-then-reject' => (static function () use ($call): never {
                $call->respond('answered');
                throw new GrpcException(StatusCode::Aborted, 'Rejected after the answer.');
            })(),
            'deny' => $call->fail(new Status(StatusCode::PermissionDenied, 'Denied.')),
            'crash' => throw new \RuntimeException('Failure at a private backend'),
            'forget' => null,
            'answer-then-crash' => (static function () use ($call): never {
                $call->respond('answered');
                throw new \RuntimeException('Failure after the answer');
            })(),
            default => $call->respond($call->getMessage()),
        };
    }
}
