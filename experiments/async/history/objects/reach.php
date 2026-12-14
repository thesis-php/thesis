<?php
declare(strict_types=1);

require __DIR__.'/common.php';
gc_disable();
pin(1);

final class Node
{
    public static WeakMap $map;
    public static array $lists = [];
    public array $children = [];
    public ?WeakReference $link = null;
    public function touch(): void {}
}
Node::$map = new WeakMap();
$tree = new Node();
$branch = new Node();
$anchor = new Node();
foreach (['children', 'weakMap', 'indirect', 'weak', 'external'] as $model) {
    for ($i = 0; $i < $count; ++$i) {
        $leaf = new Node();
        $leaf->children = array_fill(0, 10, new stdClass());
        $branch->children[] = $leaf;
    }
    switch ($model) {
        case 'children': $tree->children = [$branch]; break;
        case 'weakMap': Node::$map[$tree] = $branch; break;
        case 'indirect': $tree->link = WeakReference::create($anchor); Node::$map[$anchor] = $branch; break;
        case 'weak': $tree->link = WeakReference::create($branch); break;
        case 'external': Node::$lists[spl_object_id($tree)] = $branch; break;
    }
    for ($i = 0; $i < 5; ++$i) {
        collect();
        $tree->touch();
        $touch = collect();
        switch ($model) {
            case 'children': $tree->children[0]->children[] = null; break;
            case 'weakMap': Node::$map[$tree]->children[] = null; break;
            case 'indirect': Node::$map[$tree->link->get()]->children[] = null; break;
            case 'weak': $tree->link->get()->children[] = null; break;
            case 'external': Node::$lists[spl_object_id($tree)]->children[] = null; break;
        }
        $add = collect();
        emit(compact('model', 'touch', 'add'));
    }
    Node::$map = new WeakMap();
    Node::$lists = [];
    $tree = new Node();
    $branch = new Node();
}
