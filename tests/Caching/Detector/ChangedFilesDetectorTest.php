<?php

declare(strict_types=1);

namespace Rector\Tests\Caching\Detector;

use Nette\Utils\FileSystem;
use Rector\Caching\Detector\ChangedFilesDetector;
use Rector\Configuration\Option;
use Rector\Configuration\Parameter\SimpleParameterProvider;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector;
use Rector\Testing\PHPUnit\AbstractLazyTestCase;

final class ChangedFilesDetectorTest extends AbstractLazyTestCase
{
    private ChangedFilesDetector $changedFilesDetector;

    /**
     * @var mixed[]
     */
    private array $originalRules = [];

    /**
     * @var mixed[]
     */
    private array $originalSkip = [];

    /**
     * @var mixed[]
     */
    private array $originalFileExtensions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->changedFilesDetector = $this->make(ChangedFilesDetector::class);

        // the parameter bag is a global static shared across the whole test process, restore it after
        $this->originalRules = SimpleParameterProvider::provideArrayParameter(Option::REGISTERED_RECTOR_RULES);
        $this->originalSkip = SimpleParameterProvider::provideArrayParameter(Option::SKIP);
        $this->originalFileExtensions = SimpleParameterProvider::provideArrayParameter(Option::FILE_EXTENSIONS);
    }

    protected function tearDown(): void
    {
        SimpleParameterProvider::setParameter(Option::REGISTERED_RECTOR_RULES, $this->originalRules);
        SimpleParameterProvider::setParameter(Option::SKIP, $this->originalSkip);
        SimpleParameterProvider::setParameter(Option::FILE_EXTENSIONS, $this->originalFileExtensions);

        $this->changedFilesDetector->clear();
    }

    public function testHasFileChanged(): void
    {
        $filePath = __DIR__ . '/Source/file.php';

        $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
        $this->changedFilesDetector->addCacheableFile($filePath);
        $this->changedFilesDetector->cacheFile($filePath);

        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));
        $this->changedFilesDetector->invalidateFile($filePath);

        $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testScopedRunReusesFullRunCache(): void
    {
        $filePath = __DIR__ . '/Source/file.php';

        // full run caches the file as clean
        $this->changedFilesDetector->setActiveScope([], null);
        $this->changedFilesDetector->addCacheableFile($filePath);
        $this->changedFilesDetector->cacheFile($filePath);
        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));

        // an --only run reuses the full-run cache instead of re-analysing the file
        $this->changedFilesDetector->setActiveScope(['Rector\\SomeRule'], null);
        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testScopedCacheDoesNotLeakToFullRun(): void
    {
        $filePath = __DIR__ . '/Source/file.php';

        // a scoped run only caches under its own key
        $this->changedFilesDetector->setActiveScope(['Rector\\SomeRule'], null);
        $this->changedFilesDetector->addCacheableFile($filePath);
        $this->changedFilesDetector->cacheFile($filePath);
        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));

        // a full run must not treat the file as cached, as only one rule ran
        $this->changedFilesDetector->setActiveScope([], null);
        $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testCacheKeptWhenRuleRemoved(): void
    {
        $filePath = $this->cacheFileUnderRules([RemoveAlwaysElseRector::class, RemoveUnusedPrivateMethodRector::class]);

        // removing a rule means strictly less work, cache stays valid
        $this->applyRules([RemoveAlwaysElseRector::class]);

        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testCacheClearedWhenRuleAdded(): void
    {
        $filePath = $this->cacheFileUnderRules([RemoveAlwaysElseRector::class]);

        // adding a rule may refactor files that were clean so far, cache must drop
        $this->applyRules([RemoveAlwaysElseRector::class, RemoveUnusedPrivateMethodRector::class]);

        $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testCacheClearedWhenRuleCodeChanged(): void
    {
        $ruleClass = 'ChangingRule' . bin2hex(random_bytes(6));
        $ruleFilePath = sys_get_temp_dir() . '/' . $ruleClass . '.php';

        FileSystem::write($ruleFilePath, sprintf('<?php final class %s {}', $ruleClass), null);
        require_once $ruleFilePath;

        try {
            $filePath = $this->cacheFileUnderRules([$ruleClass]);

            $this->applyRules([$ruleClass]);
            $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));

            // the same rule name, but the new code may refactor files that were clean so far, cache must drop
            FileSystem::write($ruleFilePath, sprintf('<?php final class %s { /* new code */ }', $ruleClass), null);
            $this->applyRules([$ruleClass]);
            $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
        } finally {
            FileSystem::delete($ruleFilePath);
        }
    }

    public function testCacheKeptWhenSkipAdded(): void
    {
        SimpleParameterProvider::setParameter(Option::SKIP, [RemoveAlwaysElseRector::class]);
        $filePath = $this->cacheFileUnderRules([RemoveAlwaysElseRector::class, RemoveUnusedPrivateMethodRector::class]);

        // adding a skip means strictly less work, cache stays valid
        SimpleParameterProvider::setParameter(Option::SKIP, [RemoveAlwaysElseRector::class, RemoveUnusedPrivateMethodRector::class]);
        $this->snapshotConfiguration();

        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testCacheClearedWhenSkipRemoved(): void
    {
        SimpleParameterProvider::setParameter(Option::SKIP, [RemoveAlwaysElseRector::class, RemoveUnusedPrivateMethodRector::class]);
        $filePath = $this->cacheFileUnderRules([RemoveAlwaysElseRector::class, RemoveUnusedPrivateMethodRector::class]);

        // removing a skip re-enables transformations, cache must drop
        SimpleParameterProvider::setParameter(Option::SKIP, [RemoveAlwaysElseRector::class]);
        $this->snapshotConfiguration();

        $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testCacheClearedWhenSkipRemovedAfterClearCacheRun(): void
    {
        SimpleParameterProvider::setParameter(Option::SKIP, [RemoveAlwaysElseRector::class]);
        $this->applyRules([RemoveAlwaysElseRector::class, RemoveUnusedPrivateMethodRector::class]);

        // --clear-cache wipes the cache after the configuration snapshot was stored
        $this->changedFilesDetector->clear();

        $filePath = __DIR__ . '/Source/file.php';
        $this->changedFilesDetector->addCacheableFile($filePath);
        $this->changedFilesDetector->cacheFile($filePath);
        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));

        // the next run removes the skip, the snapshot of the cleared run must still be there to compare
        SimpleParameterProvider::setParameter(Option::SKIP, []);
        $this->snapshotConfiguration();

        $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
    }

    public function testCacheClearedWhenOutputAffectingParameterChanged(): void
    {
        SimpleParameterProvider::setParameter(Option::FILE_EXTENSIONS, ['php']);
        $filePath = $this->cacheFileUnderRules([RemoveAlwaysElseRector::class]);

        SimpleParameterProvider::setParameter(Option::FILE_EXTENSIONS, ['php', 'phtml']);
        $this->snapshotConfiguration();

        $this->assertTrue($this->changedFilesDetector->hasFileChanged($filePath));
    }

    /**
     * @param string[] $rules
     */
    private function cacheFileUnderRules(array $rules): string
    {
        $filePath = __DIR__ . '/Source/file.php';

        $this->applyRules($rules);

        $this->changedFilesDetector->addCacheableFile($filePath);
        $this->changedFilesDetector->cacheFile($filePath);

        // sanity: the file is cached as clean before the configuration change under test
        $this->assertFalse($this->changedFilesDetector->hasFileChanged($filePath));

        return $filePath;
    }

    /**
     * @param string[] $rules
     */
    private function applyRules(array $rules): void
    {
        SimpleParameterProvider::setParameter(Option::REGISTERED_RECTOR_RULES, $rules);
        $this->snapshotConfiguration();
    }

    private function snapshotConfiguration(): void
    {
        $this->changedFilesDetector->setFirstResolvedConfigFileInfo(__DIR__ . '/config.php');
    }
}
