<?php

declare(strict_types=1);

namespace Thesis\Rector;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Interface_;
use Rector\Rector\AbstractRector;

final class RemoveRedundantStringableRector extends AbstractRector
{
    public function getNodeTypes(): array
    {
        return [Class_::class, Interface_::class];
    }

    public function refactor(Node $node): ?Node
    {
        if (!$node instanceof Class_ && !$node instanceof Interface_) {
            return null;
        }

        $interfaces = $node instanceof Class_ ? $node->implements : $node->extends;
        $index = array_find_key($interfaces, fn(Name $name) => $this->isName($name, \Stringable::class));

        if ($index === null || $node->getMethod('__toString') === null) {
            return null;
        }

        if ($node instanceof Class_) {
            unset($node->implements[$index]);
        } else {
            unset($node->extends[$index]);
        }

        return $node;
    }
}
