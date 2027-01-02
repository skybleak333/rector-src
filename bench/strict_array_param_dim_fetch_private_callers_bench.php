<?php

declare(strict_types=1);

/**
 * Benchmark for the private method callers check in StrictArrayParamDimFetchRector.
 *
 * For every param of a private method used as an array, the rule resolves types of the values passed by all callers
 * in the class. A third of the methods is called with an array, a third with an unknown type
 * and a third with a value that is not always an array.
 *
 * Run on both branches to compare:
 *   php bench/strict_array_param_dim_fetch_private_callers_bench.php
 *
 * Reports the fastest round of CPU time (user+sys); wall time is noisy under concurrent load.
 */

use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Class_;
use Rector\DependencyInjection\LazyContainerFactory;
use Rector\PhpParser\Node\BetterNodeFinder;
use Rector\Testing\TestingParser\TestingParser;
use Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector;

require __DIR__ . '/../vendor/autoload.php';

const METHOD_COUNTS = [12, 48]; // private methods per class
const REPEAT = 5;
const ROUNDS = 5;               // timed rounds, the fastest is reported to filter out load noise

$rectorConfig = (new LazyContainerFactory())->create();
$rectorConfig->boot();

/** @var TestingParser $testingParser */
$testingParser = $rectorConfig->make(TestingParser::class);

/** @var BetterNodeFinder $betterNodeFinder */
$betterNodeFinder = $rectorConfig->make(BetterNodeFinder::class);

/** @var StrictArrayParamDimFetchRector $rector */
$rector = $rectorConfig->make(StrictArrayParamDimFetchRector::class);

$passedValues = ['$data', '$unknown', 'openssl_x509_parse($certificate)'];

$source = "<?php\n\nnamespace Bench;\n\n";
foreach (METHOD_COUNTS as $methodCount) {
    $source .= "final class Resolver{$methodCount}\n{\n";
    for ($i = 0; $i < $methodCount; ++$i) {
        $passedValue = $passedValues[$i % count($passedValues)];

        $source .= "    public function run{$i}(array \$data, \$unknown, string \$certificate): void\n    {\n";
        $source .= "        \$this->resolve{$i}(['name' => 'value']);\n";
        $source .= "        \$this->resolve{$i}({$passedValue});\n";
        $source .= "    }\n\n";
        $source .= "    private function resolve{$i}(\$data)\n    {\n        return \$data['name'];\n    }\n\n";
    }

    $source .= "}\n\n";
}

$tempBase = tempnam(sys_get_temp_dir(), 'bench_');
$sourceFilePath = $tempBase . '.php';
file_put_contents($sourceFilePath, $source);

$stmts = $testingParser->parseFileToDecoratedNodes($sourceFilePath);

unlink($sourceFilePath);
unlink($tempBase);

/** @var Class_[] $classes */
$classes = $betterNodeFinder->findInstanceOf($stmts, Class_::class);

$cpuSeconds = static function (): float {
    $usage = getrusage();
    return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000
        + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1_000_000;
};

foreach ($classes as $class) {
    /** @var Param[] $params */
    $params = $betterNodeFinder->findInstanceOf($class, Param::class);
    $untypedParams = array_filter($params, static fn (Param $param): bool => $param->type === null);

    // the rule adds types to the nodes, so remove them to start every run from the same class
    $run = static function () use ($rector, $class, $untypedParams): int {
        $rector->refactor($class);

        $changed = 0;
        foreach ($untypedParams as $untypedParam) {
            if ($untypedParam->type !== null) {
                $untypedParam->type = null;
                ++$changed;
            }
        }

        return $changed;
    };

    // warm up once, excluded from timing
    $changed = $run();

    $cpu = INF;
    for ($round = 0; $round < ROUNDS; ++$round) {
        $cpuStart = $cpuSeconds();
        for ($repeat = 0; $repeat < REPEAT; ++$repeat) {
            $run();
        }

        $cpu = min($cpu, $cpuSeconds() - $cpuStart);
    }

    printf(
        '%-10s changed params: %2d, fastest round CPU: %.4f s  (%.3f ms/class)%s',
        $class->name,
        $changed,
        $cpu,
        $cpu / REPEAT * 1000,
        PHP_EOL
    );
}
