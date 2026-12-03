<?php

declare(strict_types=1);

namespace Thesis\PhpCsFixer;

use PhpCsFixer\AbstractFixer;
use PhpCsFixer\DocBlock\TypeExpression;
use PhpCsFixer\FixerDefinition\CodeSample;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;

/**
 * @api
 */
final class LocalVarPhpdocFixer extends AbstractFixer
{
    #[\Override]
    public function getName(): string
    {
        return 'Thesis/local_var_phpdoc';
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        $sample = new CodeSample("<?php\n/** @var list<int> \$ids */\n\$ids = ids();\n");

        return new FixerDefinition('Omit the assigned variable name from its @var tag.', [$sample]);
    }

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isTokenKindFound(T_DOC_COMMENT) && $tokens->isTokenKindFound(T_VARIABLE);
    }

    protected function applyFix(\SplFileInfo $file, Tokens $tokens): void
    {
        foreach ($tokens->findGivenKind(T_DOC_COMMENT) as $index => $comment) {
            $variable = $tokens->getNextNonWhitespace($index);

            if ($variable === null || !$tokens[$variable]->isGivenKind(T_VARIABLE)) {
                continue;
            }

            $operator = $tokens->getNextMeaningfulToken($variable);
            $previous = $tokens->getPrevMeaningfulToken($index);

            if ($operator === null || !$tokens[$operator]->equals('=')
                || $previous === null || !$tokens[$previous]->equalsAny([';', '{', '}', [T_OPEN_TAG]])) {
                continue;
            }

            $name = preg_quote($tokens[$variable]->getContent(), '~');
            $pattern = '~^(?:/\*\*|\h*\*)\h*@var\h+(?>' . TypeExpression::REGEX_TYPES . ')\K\h+'
                . $name . '(?=\s|\*/)(?!\h+\$)~m';
            $content = preg_replace($pattern, '', $comment->getContent());
            \assert($content !== null);
            $tokens[$index] = new Token([T_DOC_COMMENT, $content]);
        }
    }
}
