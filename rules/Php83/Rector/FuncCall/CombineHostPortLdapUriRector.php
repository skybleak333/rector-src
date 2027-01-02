<?php

declare(strict_types=1);

namespace Rector\Php83\Rector\FuncCall;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use Rector\NodeAnalyzer\ExprAnalyzer;
use Rector\Rector\AbstractRector;
use Rector\RuleDoc\CodeSample\CodeSample;
use Rector\RuleDoc\RuleDefinition;
use Rector\ValueObject\PhpVersion;
use Rector\VersionBonding\Contract\MinPhpVersionInterface;

/**
 * @see https://www.php.net/manual/en/migration83.deprecated.php#migration83.deprecated.ldap
 * @see \Rector\Tests\Php83\Rector\FuncCall\CombineHostPortLdapUriRector\CombineHostPortLdapUriRectorTest
 */
final class CombineHostPortLdapUriRector extends AbstractRector implements MinPhpVersionInterface
{
    public function __construct(
        private readonly ExprAnalyzer $exprAnalyzer
    ) {
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Combine separated host and port on ldap_connect() args',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
ldap_connect('ldap://ldap.example.com', 389);
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
ldap_connect('ldap://ldap.example.com:389');
CODE_SAMPLE
                ),
            ]
        );
    }

    /**
     * @return array<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [FuncCall::class];
    }

    /**
     * @param FuncCall $node
     */
    public function refactor(Node $node): ?Node
    {
        if (! $this->isName($node, 'ldap_connect')) {
            return null;
        }

        if ($node->isPartialFunctionApplication()) {
            return null;
        }

        $args = $node->getArgs();
        if (count($args) !== 2) {
            return null;
        }

        $firstArg = $args[0]->value;
        $secondArg = $args[1]->value;

        if ($firstArg instanceof String_ && $secondArg instanceof Int_) {
            // PHP adds the scheme to a hostname only if the port is passed separately
            $uri = str_contains($firstArg->value, '://') ? $firstArg->value : 'ldap://' . $firstArg->value;
            $args[0]->value = new String_($uri . ':' . $secondArg->value);
        } elseif ($this->isDynamicUri($firstArg) && $this->exprAnalyzer->isDynamicExpr($secondArg)) {
            $args[0]->value = new Concat(new Concat($firstArg, new String_(':')), $secondArg);
        } else {
            return null;
        }

        unset($args[1]);
        $node->args = $args;

        return $node;
    }

    public function provideMinPhpVersion(): int
    {
        return PhpVersion::PHP_83;
    }

    /**
     * A single variable can be a hostname as well, and "hostname:389" is not a valid URI
     */
    private function isDynamicUri(Expr $expr): bool
    {
        if ($expr instanceof InterpolatedString) {
            return array_any(
                $expr->parts,
                static fn (Node $part): bool => $part instanceof InterpolatedStringPart
                    && str_contains($part->value, '://')
            );
        }

        return $expr instanceof Concat;
    }
}
