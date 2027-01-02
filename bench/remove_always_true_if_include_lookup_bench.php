<?php

declare(strict_types=1);

/**
 * Benchmark for RemoveAlwaysTrueIfConditionRector::refactor().
 *
 * Measures the lookup of an include in the scope of an always true condition. It runs only for
 * a condition with a variable in a file with an include, and searches it for the function around the if.
 *
 * Four groups, each in own file with methods full of always true ifs:
 * - no variable:   the condition has no variable, the lookup is not needed
 * - variable:      the condition has a variable, no include in the file
 * - other include: the same with an include in another method, so the file is searched
 * - with include:  the same with an include in every method, the ifs must stay
 *
 * Run on both branches to compare:
 *   php bench/remove_always_true_if_include_lookup_bench.php
 *
 * Reports CPU time (user+sys), the fastest repeat is the most stable number under load.
 */

use PhpParser\Node\Stmt\If_;
use Rector\Application\Provider\CurrentFileProvider;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DependencyInjection\LazyContainerFactory;
use Rector\PhpParser\Node\BetterNodeFinder;
use Rector\Testing\TestingParser\TestingParser;
use Rector\ValueObject\Application\File;

require __DIR__ . '/../vendor/autoload.php';

const METHODS = 20; // methods per group
const IFS = 5;      // always true ifs per method
const REPEAT = 6;   // outer repeats over the whole file

$rectorConfig = (new LazyContainerFactory())->create();
$rectorConfig->boot();

/** @var TestingParser $testingParser */
$testingParser = $rectorConfig->make(TestingParser::class);

/** @var BetterNodeFinder $betterNodeFinder */
$betterNodeFinder = $rectorConfig->make(BetterNodeFinder::class);

/** @var CurrentFileProvider $currentFileProvider */
$currentFileProvider = $rectorConfig->make(CurrentFileProvider::class);

$rector = $rectorConfig->make(RemoveAlwaysTrueIfConditionRector::class);

// group => [first statement of its methods, condition, statement of another method]
$groups = [
    'no variable' => ['', '1 === 1', ''],
    'variable' => ['', '! $valid', ''],
    'other include' => ['', '! $valid', "include 'legacy.php';"],
    'with include' => ["include 'legacy.php';", '! $valid', ''],
];

$cpuSeconds = static function (): float {
    $usage = getrusage();
    return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000
        + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1_000_000;
};

printf('ifs per group: %d, repeats: %d%s', METHODS * IFS, REPEAT, PHP_EOL);

foreach ($groups as $group => [$firstStmt, $condition, $otherStmt]) {
    $source = "<?php\n\nnamespace Bench;\n\nfinal class SomeClass\n{\n    public function other(): void\n    {\n        {$otherStmt}\n    }\n\n";
    for ($m = 0; $m < METHODS; ++$m) {
        $source .= "    public function run{$m}(): void\n    {\n        {$firstStmt}\n        \$valid = false;\n";
        for ($i = 0; $i < IFS; ++$i) {
            $source .= "        if ({$condition}) {\n            echo {$i};\n        }\n\n";
        }

        $source .= "    }\n\n";
    }

    $source .= "}\n";

    $sourceFilePath = sys_get_temp_dir() . '/bench_remove_always_true_if_include_' . getmypid() . '.php';
    file_put_contents($sourceFilePath, $source);

    $stmts = $testingParser->parseFileToDecoratedNodes($sourceFilePath);
    unlink($sourceFilePath);

    $file = new File($sourceFilePath, $source);
    $file->hydrateStmtsAndTokens($stmts, $stmts, []);
    $currentFileProvider->setFile($file);

    // the rule returns the inner statements and keeps the if as it is, so one parse is enough
    $ifs = $betterNodeFinder->findInstanceOf($stmts, If_::class);

    // warm up once, excluded from timing
    foreach ($ifs as $if) {
        $rector->refactor($if);
    }

    $times = [];
    $changed = 0;

    for ($repeat = 0; $repeat < REPEAT; ++$repeat) {
        $cpuStart = $cpuSeconds();

        foreach ($ifs as $if) {
            if ($rector->refactor($if) !== null) {
                ++$changed;
            }
        }

        $times[] = $cpuSeconds() - $cpuStart;
    }

    sort($times);

    printf(
        '  %-13s  changed per pass: %3d, CPU per pass: %.2f ms median, %.2f ms fastest%s',
        $group,
        $changed / REPEAT,
        $times[intdiv(REPEAT, 2)] * 1000,
        $times[0] * 1000,
        PHP_EOL
    );
}
