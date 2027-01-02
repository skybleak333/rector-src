<?php

declare(strict_types=1);

namespace Rector\Tests\PhpParser\NodeVisitor\IncludeScopeNodeVisitor;

use Iterator;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rector\NodeTypeResolver\Node\AttributeKey;
use Rector\PhpParser\NodeVisitor\IncludeScopeNodeVisitor;

final class IncludeScopeNodeVisitorTest extends TestCase
{
    /**
     * @param bool[] $expectedMarks
     */
    #[DataProvider('provideData')]
    public function test(string $code, array $expectedMarks): void
    {
        $stmts = (new ParserFactory())->createForHostVersion()
            ->parse('<?php ' . $code);
        $this->assertNotNull($stmts);

        $nodeTraverser = new NodeTraverser(new IncludeScopeNodeVisitor());
        $nodeTraverser->traverse($stmts);

        $marks = array_map(
            static fn (If_ $if): bool => $if->getAttribute(AttributeKey::IS_IN_SCOPE_WITH_INCLUDE, false),
            (new NodeFinder())->findInstanceOf($stmts, If_::class)
        );

        $this->assertSame($expectedMarks, $marks);
    }

    /**
     * @return Iterator<string, array{string, bool[]}>
     */
    public static function provideData(): Iterator
    {
        yield 'no include' => ['function run() { if ($a) {} }', [false]];
        yield 'include above and below' => ['function run() { if ($a) {} include "a.php"; if ($a) {} }', [true, true]];
        yield 'include nested in the if' => ['function run() { if ($a) { include "a.php"; } }', [true]];
        yield 'other method' => [
            'class A { function a() { include "a.php"; } function b() { if ($a) {} } }',
            [false],
        ];
        yield 'include in nested closure' => [
            'function run() { $b = function () { include "a.php"; if ($a) {} }; if ($a) {} }',
            [true, false],
        ];
        yield 'closure in function with include' => [
            'function run() { include "a.php"; $b = function () { if ($a) {} }; if ($a) {} }',
            [false, true],
        ];
        yield 'eval' => ['function run() { eval($code); if ($a) {} }', [true]];
        yield 'extract' => ['function run() { @\EXTRACT($options); if ($a) {} }', [true]];
        yield 'extract method' => ['function run() { $zip->extract($path); if ($a) {} }', [false]];
        yield 'outside of functions' => ['include "a.php"; function run() { if ($a) {} } if ($a) {}', [false, true]];
    }
}
