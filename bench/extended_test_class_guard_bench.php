<?php

declare(strict_types=1);

/**
 * Benchmark for ExtendedTestClassGuard, used by FinalizeTestCaseClassRector.
 *
 * Child classes are not part of reflection, so the first isExtended() call reads every PHP file in
 * the configured paths and searches it for "extends SomeTest". Next calls are a single hash lookup.
 *
 * This bench measures both apart, on the code of Rector itself: the scan is paid once per process,
 * the lookup once per test class. The files are in the disk cache after the warm up, so the scan
 * time is without waiting for the disk.
 *
 * Run:
 *   php bench/extended_test_class_guard_bench.php
 *
 * Reports CPU time (user+sys) and wall time; CPU is the reliable metric, wall is noisy under
 * concurrent load.
 */

use Rector\Configuration\Option;
use Rector\Configuration\Parameter\SimpleParameterProvider;
use Rector\DependencyInjection\LazyContainerFactory;
use Rector\FileSystem\FileAndDirectoryFilter;
use Rector\FileSystem\FilesystemTweaker;
use Rector\Privatization\Guard\ExtendedTestClassGuard;
use Symfony\Component\Finder\Finder;

require __DIR__ . '/../vendor/autoload.php';

const SCANS = 10;        // full scans, each with a new guard
const LOOKUPS = 200_000; // isExtended() calls on a guard that is already filled

$paths = [__DIR__ . '/../src', __DIR__ . '/../rules', __DIR__ . '/../tests', __DIR__ . '/../rules-tests'];

$rectorConfig = (new LazyContainerFactory())->create();
$rectorConfig->boot();

SimpleParameterProvider::setParameter(Option::PATHS, $paths);
SimpleParameterProvider::setParameter(Option::SOURCE, []);

$filesystemTweaker = $rectorConfig->make(FilesystemTweaker::class);
$fileAndDirectoryFilter = $rectorConfig->make(FileAndDirectoryFilter::class);

$createGuard = static fn (): ExtendedTestClassGuard => new ExtendedTestClassGuard(
    $filesystemTweaker,
    $fileAndDirectoryFilter
);

$cpuSeconds = static function (): float {
    $usage = getrusage();
    return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000
        + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1_000_000;
};

$measure = static function (callable $run) use ($cpuSeconds): array {
    $cpuStart = $cpuSeconds();
    $wallStart = hrtime(true);

    $run();

    return [
        'cpu' => $cpuSeconds() - $cpuStart,
        'wall' => (hrtime(true) - $wallStart) / 1_000_000_000,
    ];
};

$fileCount = Finder::create()->files()->name('*.php')->in($paths)->count();

// warm up autoloading and disk cache, excluded from timing
$filledGuard = $createGuard();
$filledGuard->isExtended('App\Tests\SomeTest');

$scan = $measure(static function () use ($createGuard): void {
    for ($i = 0; $i < SCANS; ++$i) {
        $createGuard()->isExtended('App\Tests\SomeTest');
    }
});

$lookup = $measure(static function () use ($filledGuard): void {
    for ($i = 0; $i < LOOKUPS; ++$i) {
        $filledGuard->isExtended('App\Tests\SomeTest');
    }
});

printf('ExtendedTestClassGuard::isExtended() benchmark%s', PHP_EOL);
printf('  files=%d scans=%d lookups=%d%s%s', $fileCount, SCANS, LOOKUPS, PHP_EOL, PHP_EOL);
printf(
    '  scan    cpu=%.4fs  wall=%.4fs  (%.1f ms/scan, %.1f us/file)%s',
    $scan['cpu'],
    $scan['wall'],
    $scan['cpu'] / SCANS * 1_000,
    $scan['cpu'] / SCANS / $fileCount * 1_000_000,
    PHP_EOL
);
printf(
    '  lookup  cpu=%.4fs  wall=%.4fs  (%.3f us/call)%s',
    $lookup['cpu'],
    $lookup['wall'],
    $lookup['cpu'] / LOOKUPS * 1_000_000,
    PHP_EOL
);
