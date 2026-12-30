<?php

declare(strict_types=1);

namespace Thesis\Kafka\Generator\Generator\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\PrettyPrinter\Standard;
use Thesis\Kafka\Generator\Generator\Ast;

/**
 * Prints the body of a generated method as PHP CS Fixer of the monorepo would leave it: a blank line before
 * a control statement and calls wrapped one argument per line where a line would be longer than 120 characters.
 *
 * @internal
 */
final class Printer extends Standard
{
    /**
     * The names of the parameters of a call, set by {@see Ast::named()}:
     * a call is wrapped only with named arguments.
     */
    public const string ARG_NAMES = 'thesisArgNames';
    private const string MULTILINE = 'thesisMultiline';
    private const int MAX_LINE_LENGTH = 120;

    /**
     * Nette indents a method body by two levels: the class and the method.
     */
    private const int BODY_INDENT = 8;

    #[\Override]
    protected function pStmts(array $nodes, bool $indent = true): string
    {
        if ($indent) {
            $this->indent();
        }

        $result = '';

        foreach ($nodes as $index => $node) {
            if ($index > 0 && self::needsBlankLine($node)) {
                $result .= "\n";
            }

            $result .= $this->nl . $this->pFitted($node);
        }

        if ($indent) {
            $this->outdent();
        }

        return $result;
    }

    #[\Override]
    protected function pMaybeMultiline(array $nodes, bool $trailingComma = false): string
    {
        $first = $nodes[0] ?? null;

        if ($first instanceof Node\Arg && $first->getAttribute(self::MULTILINE) === true) {
            return $this->pCommaSeparatedMultiline($nodes, trailingComma: true) . $this->nl;
        }

        return parent::pMaybeMultiline($nodes, $trailingComma);
    }

    #[\Override]
    protected function pMatchArm(Node\MatchArm $node): string
    {
        if ($node->conds === null) {
            return 'default => ' . $this->p($node->body);
        }

        if (\count($node->conds) === 1) {
            return $this->pKey($node->conds[0]) . $this->p($node->body);
        }

        $indent = $this->newline . str_repeat(' ', $this->indentLevel);

        return implode(
            separator: ',' . $indent,
            array: array_map($this->p(...), \array_slice($node->conds, 0, -1)),
        ) . ',' . $indent
            . $this->pKey(array_last($node->conds))
            . $this->p($node->body);
    }

    /**
     * Prints a statement, wrapping the arguments of its calls from the outermost one until every line fits.
     */
    private function pFitted(Node $node): string
    {
        $code = $this->p($node);

        if (!$node instanceof Stmt\Expression && !$node instanceof Stmt\Return_) {
            return $code;
        }

        // A statement may be shared by several branches at other depths: only the copy printed here is wrapped.
        $node = array_first(new NodeTraverser(new CloningVisitor())->traverse([$node]));
        \assert($node !== null);

        foreach (self::wrappableCalls($node) as $call) {
            if ($this->fits($code)) {
                break;
            }

            /** @var list<non-empty-string> */
            $names = $call->getAttribute(self::ARG_NAMES);

            foreach ($call->getArgs() as $position => $arg) {
                // @phpstan-ignore offsetAccess.notFound (Each argument has a matching name.)
                $arg->name = new Node\Identifier($names[$position]);
                $arg->setAttribute(self::MULTILINE, true);
            }

            $code = $this->p($node);
        }

        return $code;
    }

    private function fits(string $code): bool
    {
        foreach (explode("\n", $code) as $number => $line) {
            $column = self::BODY_INDENT + ($number === 0 ? $this->indentLevel : 0);

            if ($column + \strlen($line) > self::MAX_LINE_LENGTH) {
                return false;
            }
        }

        return true;
    }

    /**
     * Finds the calls with named parameters, the outermost first.
     *
     * @return list<Expr\New_|Expr\MethodCall|Expr\StaticCall>
     */
    private static function wrappableCalls(Node $node): array
    {
        /** @var list<Expr\New_|Expr\MethodCall|Expr\StaticCall> */
        return new NodeFinder()->find($node, self::isWrappable(...));
    }

    private static function isWrappable(Node $node): bool
    {
        $isCall = $node instanceof Expr\New_ || $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall;

        return $isCall && $node->getArgs() !== [] && \is_array($node->getAttribute(self::ARG_NAMES));
    }

    /**
     * PHP CS Fixer puts a blank line before these statements unless they open a block.
     */
    private static function needsBlankLine(Node $node): bool
    {
        return $node instanceof Stmt\If_
            || $node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Return_
            || $node instanceof Stmt\Continue_
            || $node instanceof Stmt\TryCatch
            || ($node instanceof Stmt\Expression && $node->expr instanceof Expr\Throw_);
    }
}
