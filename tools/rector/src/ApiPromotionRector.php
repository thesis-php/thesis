<?php

declare(strict_types=1);

namespace Thesis\Rector;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Property;
use Rector\BetterPhpDocParser\PhpDocInfo\PhpDocInfoFactory;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Rector\AbstractRector;

final class ApiPromotionRector extends AbstractRector
{
    public function __construct(
        private readonly ClassPropertyAssignToConstructorPromotionRector $promote,
        private readonly PhpDocInfoFactory $docs,
    ) {}

    public function getNodeTypes(): array
    {
        return [Class_::class];
    }

    public function refactor(Node $node): ?Node
    {
        if (!$node instanceof Class_) {
            return null;
        }

        $constructor = $node->getMethod('__construct');

        if ($constructor === null || $constructor->stmts === null) {
            return null;
        }

        $doc = $this->docs->createFromNode($constructor);

        if ($doc?->hasByName('internal') !== true || $this->docs->createFromNode($node)?->hasByName('api') !== true) {
            return $this->promote->refactor($node);
        }

        // PhpStorm treats a promoted property as internal when its constructor is internal.
        $public = array_filter($constructor->params, static fn(Param $param) => $param->isPublic());

        if ($public === []) {
            return null;
        }

        // A hook on any promoted property could observe the new initialization order.
        if (array_any($constructor->params, static fn(Param $param) => $param->hooks !== [])) {
            throw new \LogicException("Expand public properties of {$node->name} manually to preserve hook order.");
        }

        $properties = [];
        $assignments = [];

        foreach ($public as $param) {
            $name = $this->getName($param);

            if ($param->byRef || $param->attrGroups !== [] || $param->getComments() !== []) {
                throw new \LogicException(
                    "Declare {$node->name}::\${$name} separately to preserve references, attributes or comments.",
                );
            }

            $property = new Property($param->flags, [new PropertyItem($name)], type: $param->type);
            $tag = $doc->getParamTagValueByName($name);

            if ($tag !== null) {
                $text = rtrim("{$tag->type} {$tag->description}");
                $text = str_replace("\n", "\n * ", $text);
                $property->setDocComment(new Doc("/**\n * @var {$text}\n */"));
            }

            $properties[] = $property;
            $assignments[] = new Expression($this->nodeFactory->createPropertyAssignment($name));
            $param->flags = 0;
        }

        $members = array_values($node->stmts);
        $position = array_search($constructor, $members, strict: true);
        \assert($position !== false);
        array_splice($members, $position, 0, $properties);
        $node->stmts = $members;
        array_unshift($constructor->stmts, ...$assignments);

        return $node;
    }
}
