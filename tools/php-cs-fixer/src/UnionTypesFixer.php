<?php

declare(strict_types=1);

namespace Thesis\PhpCsFixer;

use PhpCsFixer\AbstractFixer;
use PhpCsFixer\DocBlock\TypeExpression;
use PhpCsFixer\FixerDefinition\CodeSample;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\Tokenizer\CT;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;

/**
 * @api
 */
final class UnionTypesFixer extends AbstractFixer
{
    private const int CALLABLE_RANK = 10;
    private const array TYPE_TOKENS = [
        T_STRING, T_NS_SEPARATOR, T_STATIC, T_CALLABLE, CT::T_NAMESPACE_OPERATOR, CT::T_ARRAY_TYPEHINT,
        CT::T_TYPE_ALTERNATION, CT::T_TYPE_INTERSECTION,
        CT::T_DISJUNCTIVE_NORMAL_FORM_TYPE_PARENTHESIS_OPEN, CT::T_DISJUNCTIVE_NORMAL_FORM_TYPE_PARENTHESIS_CLOSE,
    ];

    #[\Override]
    public function getName(): string
    {
        return 'Thesis/union_types';
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        $sample = new CodeSample("<?php\nfunction load(User|string|null \$user): void {}\n");

        return new FixerDefinition('Order union types consistently in declarations and PHPDoc.', [$sample]);
    }

    #[\Override]
    public function getPriority(): int
    {
        return -2;
    }

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isAnyTokenKindsFound([CT::T_TYPE_ALTERNATION, T_DOC_COMMENT]);
    }

    protected function applyFix(\SplFileInfo $file, Tokens $tokens): void
    {
        $after = 0;

        foreach ($tokens->findGivenKind(CT::T_TYPE_ALTERNATION) as $index => $pipe) {
            if ($index < $after) {
                continue;
            }

            $before = $tokens->getTokenNotOfKindsSibling($index, -1, self::TYPE_TOKENS);
            $after = $tokens->getTokenNotOfKindsSibling($index, 1, self::TYPE_TOKENS);
            \assert($before !== null && $after !== null);
            self::declaration($tokens, $before + 1, $after - 1, $pipe);
        }

        foreach ($tokens->findGivenKind(T_DOC_COMMENT) as $index => $comment) {
            if (!str_contains($comment->getContent(), '|')) {
                continue;
            }

            $pattern = '~^(?:/\*\*|\h*\*)\h*@(?:phpstan-|psalm-)?'
                . '(?:param(?:-out)?|return|var|property(?:-read|-write)?|extends|implements|type\h+\w+)\h+\K'
                . TypeExpression::REGEX_TYPES . '(?=\s|\*/|$)~m';
            $content = preg_replace_callback(
                $pattern,
                static function (array $match) {
                    \assert(isset($match[0]));

                    return new TypeExpression($match[0], null, [])->mapTypes(self::phpdoc(...))->toString();
                },
                $comment->getContent(),
            );
            \assert($content !== null);
            $tokens[$index] = new Token([T_DOC_COMMENT, $content]);
        }
    }

    private static function declaration(Tokens $tokens, int $start, int $end, Token $pipe): void
    {
        $parts = [];
        $position = $start;
        $union = $tokens->generatePartialCode($start, $end);

        foreach (explode('|', $union) as $name) {
            // A comment or line break can split the union or an intersection inside it.
            if ($name === '' || isset($parts[$name]) || str_starts_with($name, '(') !== str_ends_with($name, ')')) {
                return;
            }

            while ($position <= $end && !$tokens[$position]->isGivenKind(CT::T_TYPE_ALTERNATION)) {
                $parts[$name][] = $tokens[$position++];
            }

            ++$position;
        }

        uksort($parts, self::compare(...));

        // nullable_type_declaration skips typed class constants.
        if (\count($parts) === 2 && isset($parts['null']) && !str_contains($union, '&')) {
            $before = $tokens->getPrevMeaningfulToken($start);
            $after = $tokens->getNextMeaningfulToken($end);
            \assert($before !== null && $after !== null);

            if ($tokens[$before]->isGivenKind(T_CONST) && $tokens[$after]->isGivenKind(T_STRING)) {
                $tokens->overrideRange($start, $end, [new Token([CT::T_NULLABLE_TYPE, '?']), ...array_last($parts)]);

                return;
            }
        }

        $sorted = [];

        foreach ($parts as $part) {
            if ($sorted !== []) {
                $sorted[] = $pipe;
            }

            array_push($sorted, ...$part);
        }

        $tokens->overrideRange($start, $end, $sorted);
    }

    private static function phpdoc(TypeExpression $expression): TypeExpression
    {
        if (!$expression->isUnionType()) {
            return $expression;
        }

        $types = $expression->getTypes();
        usort($types, self::compare(...));

        if (\count($types) === 2 && $types[0] === 'null') {
            $type = $types[1];

            if (str_starts_with($type, '(') && str_ends_with($type, ')') && self::rank($type) === self::CALLABLE_RANK) {
                $type = substr($type, 1, -1);
            }

            if (!str_starts_with($type, '(') && !str_starts_with($type, '?')
                && !new TypeExpression($type, null, [])->isCompositeType()) {
                return new TypeExpression('?' . $type, null, []);
            }
        }

        return new TypeExpression(implode('|', $types), null, []);
    }

    private static function compare(string $a, string $b): int
    {
        return self::rank($a) <=> self::rank($b);
    }

    private static function rank(string $type): int
    {
        if (str_starts_with($type, "'") || str_starts_with($type, '"')) {
            return 4;
        }

        if (is_numeric($type)) {
            return strpbrk($type, '.eE') === false ? 2 : 3;
        }

        $name = ltrim($type, '(\\');
        $name = strtolower(substr($name, 0, strcspn($name, '<{(')));

        return match ($name) {
            'null' => 0,
            'bool', 'false', 'true' => 1,
            'int', 'positive-int', 'negative-int', 'non-negative-int', 'non-positive-int', 'non-zero-int' => 2,
            'float' => 3,
            'string', 'scalar', 'array-key' => 4,
            'resource', 'closed-resource', 'open-resource' => 5,
            'array', 'list', 'non-empty-array', 'non-empty-list' => 6,
            'iterable' => 7,
            'object' => 8,
            'callable', 'closure', 'pure-callable', 'pure-closure' => self::CALLABLE_RANK,
            default => str_ends_with($name, '-string') ? 4 : 9,
        };
    }
}
