<?php

namespace Rector\Tests\DeadCode\Rector\If_\ReduceAlwaysFalseIfOrRector\Fixture;

final class SkipIsResource
{
    public function createReader(string $path)
    {
        $stream = fopen($path, 'r');
        if (! is_resource($stream)) {
            return null;
        }

        return static function () use ($stream) {
            if (! is_resource($stream) || feof($stream)) {
                throw new \RuntimeException('Cannot read the stream');
            }

            return fgets($stream);
        };
    }
}
