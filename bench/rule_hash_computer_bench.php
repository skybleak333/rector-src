<?php

declare(strict_types=1);

/**
 * Benchmark for RuleHashComputer, that hashes every registered rule once per run.
 *
 * Hashes all rules of rector-src and its installed extensions, a project registers only part of them.
 * The "class name only" row is the previous behavior, without the rule file and package version.
 *
 * Run:
 *   php bench/rule_hash_computer_bench.php
 *
 * Reports median, min and max wall time. Files are in the disk cache already, a cold disk is slower.
 */

use Rector\Caching\Config\RuleHashComputer;
use Rector\Contract\Rector\RectorInterface;
use Rector\Util\FileHasher;

require __DIR__ . '/../vendor/autoload.php';

const REPEAT = 25;

$directories = [
    __DIR__ . '/../rules',
    ...glob(__DIR__ . '/../vendor/rector/*/rules'),
    ...glob(__DIR__ . '/../vendor/rector/*/src'),
];

$ruleClasses = [];
foreach ($directories as $directory) {
    $fileInfos = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $directory,
        FilesystemIterator::SKIP_DOTS
    ));

    foreach ($fileInfos as $fileInfo) {
        if (! str_ends_with($fileInfo->getFilename(), 'Rector.php')) {
            continue;
        }

        if (preg_match('#^namespace (.+);#m', file_get_contents($fileInfo->getPathname()), $match) !== 1) {
            continue;
        }

        $className = $match[1] . '\\' . $fileInfo->getBasename('.php');
        if (! is_a($className, RectorInterface::class, true)) {
            continue;
        }

        if ((new ReflectionClass($className))->isAbstract()) {
            continue;
        }

        $ruleClasses[] = $className;
    }
}

$measure = static function (callable $hashRules): array {
    $times = [];
    for ($repeat = 0; $repeat < REPEAT; ++$repeat) {
        $start = hrtime(true);
        $hashRules();
        $times[] = (hrtime(true) - $start) / 1_000_000;
    }

    sort($times);

    return $times;
};

$rows = [
    'class name only' => $measure(
        static fn (): array => array_map(
            static fn (string $ruleClass): string => sha1(serialize($ruleClass)),
            $ruleClasses
        )
    ),
    // a new instance each time, so the package versions are read again
    'RuleHashComputer' => $measure(
        static fn (): array => array_map((new RuleHashComputer(new FileHasher()))->compute(...), $ruleClasses)
    ),
];

printf('RuleHashComputer benchmark, rules=%d repeat=%d%s', count($ruleClasses), REPEAT, PHP_EOL);

foreach ($rows as $name => $times) {
    printf(
        '  %-18s median=%.2f ms  min=%.2f ms  max=%.2f ms%s',
        $name,
        $times[intdiv(REPEAT, 2)],
        $times[0],
        $times[REPEAT - 1],
        PHP_EOL
    );
}
