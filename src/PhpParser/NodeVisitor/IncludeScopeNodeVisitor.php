<?php

declare(strict_types=1);

namespace Rector\PhpParser\NodeVisitor;

use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeVisitorAbstract;
use Rector\Contract\PhpParser\NodeTypeDecoratingNodeVisitorInterface;
use Rector\NodeTypeResolver\Node\AttributeKey;

/**
 * Marks ifs that share the variable scope with an include, eval() or extract(), in the same function
 * or in the file outside of functions
 */
final class IncludeScopeNodeVisitor extends NodeVisitorAbstract implements NodeTypeDecoratingNodeVisitorInterface
{
    /**
     * @var If_[]
     */
    private array $ifs = [];

    private bool $hasInclude = false;

    /**
     * @var array<array{If_[], bool}>
     */
    private array $outerScopes = [];

    /**
     * @return array<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [FunctionLike::class, If_::class, Include_::class, Eval_::class, FuncCall::class];
    }

    /**
     * @param Node[] $nodes
     */
    public function beforeTraverse(array $nodes): null
    {
        $this->ifs = [];
        $this->hasInclude = false;
        $this->outerScopes = [];

        return null;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof If_) {
            $this->ifs[] = $node;
        } elseif ($node instanceof Include_ || $node instanceof Eval_ || ($node instanceof FuncCall && $this->isExtract($node))) {
            $this->hasInclude = true;
        } elseif ($node instanceof FunctionLike) {
            $this->outerScopes[] = [$this->ifs, $this->hasInclude];
            $this->ifs = [];
            $this->hasInclude = false;
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof FunctionLike) {
            $this->decorateIfs();
            [$this->ifs, $this->hasInclude] = array_pop($this->outerScopes) ?? [[], false];
        }

        return null;
    }

    /**
     * @param Node[] $nodes
     */
    public function afterTraverse(array $nodes): null
    {
        $this->decorateIfs();
        $this->ifs = [];

        return null;
    }

    private function isExtract(FuncCall $funcCall): bool
    {
        return $funcCall->name instanceof Name && $funcCall->name->toLowerString() === 'extract';
    }

    private function decorateIfs(): void
    {
        if (! $this->hasInclude) {
            return;
        }

        foreach ($this->ifs as $if) {
            $if->setAttribute(AttributeKey::IS_IN_SCOPE_WITH_INCLUDE, true);
        }
    }
}
