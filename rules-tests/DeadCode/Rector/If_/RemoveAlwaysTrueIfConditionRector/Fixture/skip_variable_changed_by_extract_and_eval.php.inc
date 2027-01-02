<?php

namespace Rector\Tests\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector\Fixture;

final class SkipVariableChangedByExtractAndEval
{
    public function format(string $value, array $options): string
    {
        $escape = true;
        extract($options);

        if ($escape) {
            return htmlspecialchars($value);
        }

        return $value;
    }

    public function isSkipped(string $condition, int $number): bool
    {
        $isMet = false;
        eval('$isMet = ' . $condition . ';');

        if (! $isMet && $number > 5) {
            return true;
        }

        return false;
    }
}
