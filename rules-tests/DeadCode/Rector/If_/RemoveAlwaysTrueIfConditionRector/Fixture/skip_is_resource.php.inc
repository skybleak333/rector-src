<?php

namespace Rector\Tests\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector\Fixture;

final class SkipIsResource
{
    public function copy(string $path): bool
    {
        $stream = fopen($path, 'r');
        if (! is_resource($stream)) {
            return false;
        }

        try {
            return $this->write($stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function copyWithVariable(string $path): bool
    {
        $stream = fopen($path, 'r');
        if (! \is_resource($stream)) {
            return false;
        }

        $isWritten = $this->write($stream);

        $isOpen = \is_resource($stream);
        if ($isOpen) {
            fclose($stream);
        }

        return $isWritten;
    }

    private function write($stream): bool
    {
        return fclose($stream);
    }
}
