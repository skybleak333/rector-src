<?php

declare(strict_types=1);

/**
 * Benchmark for PrivatizeFinalClassPropertyRector::refactor().
 *
 * Measures the lookup of a child property in the methods of its parent class. Before, only
 * $this->name was compared by name. Now a fetch on any object is, e.g. $child->name, and a dynamic
 * fetch on $this or static, e.g. $this->{$name}, counts as a use of any property.
 *
 * Seven groups, each with final classes that extend one parent class full of property fetches:
 * - this fetch:     the parent uses other properties on $this
 * - object fetch:   the parent uses other properties on another object, the newly compared case
 * - child write:    the parent writes the child properties on another object, they must stay protected
 * - static fetch:   the parent uses other properties on static
 * - dynamic object: the parent uses dynamic properties on another object, the search goes through all
 * - dynamic this:   the parent uses dynamic properties on $this, child ones must stay protected
 * - dynamic static: the parent uses dynamic properties on static, child ones must stay protected
 *
 * Run on both branches to compare:
 *   php bench/privatize_final_class_property_parent_lookup_bench.php
 *
 * Reports CPU time (user+sys), the fastest repeat is the most stable number under load. Compare
 * each group only with itself: the parent class is searched from the start of the file, so the
 * later groups cost more.
 */

use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use Rector\Application\Provider\CurrentFileProvider;
use Rector\DependencyInjection\LazyContainerFactory;
use Rector\PhpParser\Node\BetterNodeFinder;
use Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector;
use Rector\Testing\TestingParser\TestingParser;
use Rector\ValueObject\Application\File;

require __DIR__ . '/../vendor/autoload.php';

const CLASSES = 10;         // final child classes per group
const PROPERTIES = 10;      // protected properties per child class
const PARENT_METHODS = 20;  // methods of the parent class
const PARENT_FETCHES = 10;  // property fetches per parent method
const REPEAT = 6;           // outer repeats over the whole file

$rectorConfig = (new LazyContainerFactory())->create();
$rectorConfig->boot();

/** @var TestingParser $testingParser */
$testingParser = $rectorConfig->make(TestingParser::class);

/** @var BetterNodeFinder $betterNodeFinder */
$betterNodeFinder = $rectorConfig->make(BetterNodeFinder::class);

/** @var CurrentFileProvider $currentFileProvider */
$currentFileProvider = $rectorConfig->make(CurrentFileProvider::class);

$rector = $rectorConfig->make(PrivatizeFinalClassPropertyRector::class);

// group => [prefix of its classes, object and property prefix fetched in the parent class]
$groups = [
    'this fetch' => ['ThisFetch', '$this->other'],
    'object fetch' => ['ObjectFetch', '$object->other'],
    'child write' => ['ChildWrite', '$object->name'],
    'static fetch' => ['StaticFetch', 'static::$other'],
    'dynamic object' => ['DynamicObject', '$object->$other'],
    'dynamic this' => ['DynamicThis', '$this->$other'],
    'dynamic static' => ['DynamicStatic', 'static::$$other'],
];

// all classes live in one file, as reflection only sees the first parsed file
$source = "<?php\n\nnamespace Bench;\n\n";
foreach ($groups as [$classPrefix, $fetch]) {
    $source .= "abstract class {$classPrefix}Parent\n{\n";
    for ($m = 0; $m < PARENT_METHODS; ++$m) {
        $source .= "    public function run{$m}(\$object)\n    {\n";
        for ($f = 0; $f < PARENT_FETCHES; ++$f) {
            $source .= "        {$fetch}{$f} = {$f};\n";
        }

        $source .= "    }\n\n";
    }

    $source .= "}\n\n";
}

foreach ($groups as [$classPrefix]) {
    for ($c = 0; $c < CLASSES; ++$c) {
        $source .= "final class {$classPrefix}{$c} extends {$classPrefix}Parent\n{\n";
        for ($p = 0; $p < PROPERTIES; ++$p) {
            $source .= "    protected \$name{$p};\n";
        }

        $source .= "}\n\n";
    }
}

$sourceFilePath = sys_get_temp_dir() . '/bench_privatize_final_class_property_' . getmypid() . '.php';
file_put_contents($sourceFilePath, $source);

$cpuSeconds = static function (): float {
    $usage = getrusage();
    return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000
        + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1_000_000;
};

/**
 * Parsed again before each repeat, as the rule changes the visibility of properties.
 *
 * @return array<string, Class_[]>
 */
$collectClassesByGroup = static function () use (
    $groups,
    $source,
    $sourceFilePath,
    $testingParser,
    $betterNodeFinder,
    $currentFileProvider
): array {
    /** @var Stmt[] $stmts */
    $stmts = $testingParser->parseFileToDecoratedNodes($sourceFilePath);

    $file = new File($sourceFilePath, $source);
    $file->hydrateStmtsAndTokens($stmts, $stmts, []);
    $currentFileProvider->setFile($file);

    $finalClasses = array_filter(
        $betterNodeFinder->findInstanceOf($stmts, Class_::class),
        static fn (Class_ $class): bool => $class->isFinal()
    );

    return array_combine(array_keys($groups), array_chunk($finalClasses, CLASSES));
};

printf(
    'classes: %d, properties per class: %d, parent fetches: %d, repeats: %d%s',
    CLASSES,
    PROPERTIES,
    PARENT_METHODS * PARENT_FETCHES,
    REPEAT,
    PHP_EOL
);

// warm up autoloading/reflection caches once, excluded from timing
foreach ($collectClassesByGroup() as $classes) {
    foreach ($classes as $class) {
        $rector->refactor($class);
    }
}

$times = [];
$changed = array_fill_keys(array_keys($groups), 0);

for ($repeat = 0; $repeat < REPEAT; ++$repeat) {
    foreach ($collectClassesByGroup() as $group => $classes) {
        $cpuStart = $cpuSeconds();

        foreach ($classes as $class) {
            if ($rector->refactor($class) !== null) {
                ++$changed[$group];
            }
        }

        $times[$group][] = $cpuSeconds() - $cpuStart;
    }
}

unlink($sourceFilePath);

foreach ($times as $group => $groupTimes) {
    sort($groupTimes);

    printf(
        '  %-14s  changed per pass: %2d, CPU per pass: %.2f ms median, %.2f ms fastest%s',
        $group,
        $changed[$group] / REPEAT,
        $groupTimes[intdiv(REPEAT, 2)] * 1000,
        $groupTimes[0] * 1000,
        PHP_EOL
    );
}
