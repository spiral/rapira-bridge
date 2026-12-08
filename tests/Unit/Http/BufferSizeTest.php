<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Unit\Http;

use Spiral\Http\Config\HttpConfig;
use Spiral\RapiraBridge\Http\Internal\BufferSize;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
final class BufferSizeTest
{
    #[DataSet([null, 64], 'unset')]
    #[DataSet([0, 64], 'zero')]
    #[DataSet([-1, 64], 'negative')]
    #[DataSet([1, 1], 'one byte')]
    #[DataSet([4096, 4096], 'set')]
    public function takesTheChunkSizeOfTheHttpConfig(?int $chunkSize, int $expected): void
    {
        Assert::same(BufferSize::from(new HttpConfig(['chunkSize' => $chunkSize]), 64), $expected);
    }
}
