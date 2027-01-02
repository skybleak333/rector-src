<?php

declare(strict_types=1);

/**
 * Benchmark for RemoveDeadStmtRector::refactor() on array dim fetches.
 *
 * Measures the type check of the fetched value, that decides if the statement can call offsetGet().
 *
 * Six groups, each in own file with methods full of dim fetch statements:
 * - array, string: the value cannot be an object, the statements are removed
 * - nested array:  the same with 3 levels, so the type is checked on each of them
 * - array access:  the value is surely ArrayAccess, the statements must stay
 * - nullable:      the value can be ArrayAccess, the statements must stay
 * - unknown:       the value has no type, the statements must stay
 *
 * Run on both branches to compare:
 *   php bench/remove_dead_stmt_dim_fetch_bench.php
 *
 * Reports CPU time (user+sys), the fastest repeat is the most stable number under load.
 */

use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Stmt\Expression;
use Rector\Application\Provider\CurrentFileProvider;
use Rector\DeadCode\Rector\Expression\RemoveDeadStmtRector;
use Rector\DependencyInjection\LazyContainerFactory;
use Rector\PhpParser\Node\BetterNodeFinder;
use Rector\Testing\TestingParser\TestingParser;
use Rector\ValueObject\Application\File;

require __DIR__ . '/../vendor/autoload.php';

const METHODS = 20; // methods per group
const STMTS = 10;   // dim fetch statements per method
const REPEAT = 200; // outer repeats over the whole file

$rectorConfig = (new LazyContainerFactory())->create();
$rectorConfig->boot();

/** @var TestingParser $testingParser */
$testingParser = $rectorConfig->make(TestingParser::class);

/** @var BetterNodeFinder $betterNodeFinder */
$betterNodeFinder = $rectorConfig->make(BetterNodeFinder::class);

/** @var CurrentFileProvider $currentFileProvider */
$currentFileProvider = $rectorConfig->make(CurrentFileProvider::class);

$rector = $rectorConfig->make(RemoveDeadStmtRector::class);

// group => [docblock type, native type, fetched dims]
$groups = [
    'array' => ['array<string, int>', 'array ', "['foo']"],
    'string' => ['string', 'string ', '[0]'],
    'nested array' => ['array<string, array<string, array<string, int>>>', 'array ', "['foo']['bar']['baz']"],
    'array access' => ['\ArrayObject', '\ArrayObject ', "['foo']"],
    'nullable' => ['\ArrayObject|null', '?\ArrayObject ', "['foo']"],
    'unknown' => ['mixed', '', "['foo']"],
];

$cpuSeconds = static function (): float {
    $usage = getrusage();
    return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000
        + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1_000_000;
};

printf('statements per group: %d, repeats: %d%s', METHODS * STMTS, REPEAT, PHP_EOL);

foreach ($groups as $group => [$docType, $nativeType, $dims]) {
    $source = "<?php\n\nnamespace Bench;\n\nfinal class SomeClass\n{\n";
    for ($m = 0; $m < METHODS; ++$m) {
        $source .= "    /**\n     * @param {$docType} \$value\n     */\n";
        $source .= "    public function run{$m}({$nativeType}\$value): void\n    {\n";
        $source .= str_repeat("        \$value{$dims};\n", STMTS);
        $source .= "    }\n\n";
    }

    $source .= "}\n";

    $sourceFilePath = sys_get_temp_dir() . '/bench_remove_dead_stmt_dim_fetch_' . getmypid() . '.php';
    file_put_contents($sourceFilePath, $source);

    $stmts = $testingParser->parseFileToDecoratedNodes($sourceFilePath);
    unlink($sourceFilePath);

    $file = new File($sourceFilePath, $source);
    $file->hydrateStmtsAndTokens($stmts, $stmts, []);
    $currentFileProvider->setFile($file);

    // the rule only reports the removal and keeps the node as it is, so one parse is enough
    $expressions = array_filter(
        $betterNodeFinder->findInstanceOf($stmts, Expression::class),
        static fn (Expression $expression): bool => $expression->expr instanceof ArrayDimFetch
    );

    // warm up once, excluded from timing
    foreach ($expressions as $expression) {
        $rector->refactor($expression);
    }

    $times = [];
    $changed = 0;

    for ($repeat = 0; $repeat < REPEAT; ++$repeat) {
        $cpuStart = $cpuSeconds();

        foreach ($expressions as $expression) {
            if ($rector->refactor($expression) !== null) {
                ++$changed;
            }
        }

        $times[] = $cpuSeconds() - $cpuStart;
    }

    sort($times);

    printf(
        '  %-12s  changed per pass: %3d, CPU per pass: %.2f ms median, %.2f ms fastest%s',
        $group,
        $changed / REPEAT,
        $times[intdiv(REPEAT, 2)] * 1000,
        $times[0] * 1000,
        PHP_EOL
    );
}
