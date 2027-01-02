<?php

declare(strict_types=1);

namespace Rector\Tests\Caching\Config\RuleHashComputer;

use Nette\Utils\FileSystem;
use Nette\Utils\Json;
use PHPUnit\Framework\TestCase;
use Rector\Caching\Config\RuleHashComputer;
use Rector\Contract\Rector\RectorInterface;
use Rector\Util\FileHasher;

final class RuleHashComputerTest extends TestCase
{
    private string $projectDirectory;

    protected function setUp(): void
    {
        $this->projectDirectory = sys_get_temp_dir() . '/rector_rule_hash_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        FileSystem::delete($this->projectDirectory);
    }

    public function testPackageRule(): void
    {
        $ruleClass = 'SomeRule' . bin2hex(random_bytes(6));
        $ruleFilePath = $this->projectDirectory . '/vendor/acme/rules/src/Rector/SomeRule.php';
        FileSystem::write($ruleFilePath, sprintf('<?php final class %s {}', $ruleClass), null);
        require_once $ruleFilePath;

        /** @var class-string<RectorInterface> $ruleClass */
        $this->installPackages([
            'acme/rules' => ['1.0.0', 'aaa'],
            'acme/other' => ['1.0.0', 'aaa'],
        ]);
        $originalHash = $this->computeHash($ruleClass);

        // another package has no effect on the rule
        $this->installPackages([
            'acme/rules' => ['1.0.0', 'aaa'],
            'acme/other' => ['2.0.0', 'bbb'],
        ]);
        $this->assertSame($originalHash, $this->computeHash($ruleClass));

        // the rule file is the same, but the classes it uses might have changed
        $this->installPackages([
            'acme/rules' => ['1.1.0', 'aaa'],
        ]);
        $this->assertNotSame($originalHash, $this->computeHash($ruleClass));

        // the version of a "dev-main" package stays the same, only the commit is different
        $this->installPackages([
            'acme/rules' => ['1.0.0', 'bbb'],
        ]);
        $this->assertNotSame($originalHash, $this->computeHash($ruleClass));
    }

    public function testRuleWithoutFile(): void
    {
        $ruleClass = 'SomeRule' . bin2hex(random_bytes(6));
        eval(sprintf('final class %s {}', $ruleClass));

        /** @var class-string<RectorInterface> $ruleClass */
        $this->assertSame($this->computeHash($ruleClass), $this->computeHash($ruleClass));
    }

    /**
     * @param class-string<RectorInterface> $ruleClass
     */
    private function computeHash(string $ruleClass): string
    {
        $ruleHashComputer = new RuleHashComputer(new FileHasher());

        return $ruleHashComputer->compute($ruleClass);
    }

    /**
     * @param array<string, array{string, string}> $packages
     */
    private function installPackages(array $packages): void
    {
        $installedPackages = [];
        foreach ($packages as $name => [$version, $reference]) {
            $installedPackages[] = [
                'name' => $name,
                'version' => $version,
                'dist' => [
                    'reference' => $reference,
                ],
            ];
        }

        FileSystem::write(
            $this->projectDirectory . '/vendor/composer/installed.json',
            Json::encode([
                'packages' => $installedPackages,
            ]),
            null
        );
    }
}
