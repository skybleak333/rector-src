<?php

namespace Rector\Tests\DeadCode\Rector\If_\ReduceAlwaysFalseIfOrRector\Fixture;

final class SkipVariableChangedByExtract
{
    public function run(array $options, int $number): string
    {
        $isForced = false;
        extract($options);

        if ($isForced || $number > 50) {
            return 'yes';
        }

        return 'no';
    }
}
