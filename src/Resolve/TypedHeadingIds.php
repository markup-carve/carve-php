<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;
use MarkupCarve\Carve\Utf8;

/**
 * Reserves authored ids, then assigns generated heading ids on open typed builders before closure.
 *
 * @internal
 */
final class TypedHeadingIds
{
    /**
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    public function __construct(private TypedLeafFactory $leaves, private string $policy)
    {
    }

    public function prepare(TypedFrameBuilder $root): void
    {
        if ($this->policy === 'off') {
            return;
        }
        $this->reserveAuthored($root);
        $stack = [$root];
        while ($stack !== []) {
            $builder = array_pop($stack);
            if ($builder->frame->kind === Frame::FOOTNOTE || $builder->frame->kind === Frame::SNIPPET_DEF) {
                continue;
            }
            if ($builder->frame->kind === Frame::HEADING) {
                $this->assign($builder);

                continue;
            }
            for ($at = count($builder->children); $at > 0;) {
                $child = $builder->children[--$at];
                if ($child instanceof TypedFrameBuilder) {
                    $stack[] = $child;
                }
            }
        }
    }

    private function assign(TypedFrameBuilder $heading): void
    {
        if ($heading->frame->attrs?->id !== null) {
            return;
        }
        $heading->inlineChildren ??= $this->leaves->plainInline($heading->frame, $heading->hardBreaks);
        $plain = (new TypedPlainText())->of($heading->inlineChildren);
        $slug = Slug::of($plain, $this->policy);
        $next = $this->suffix[$slug] ?? 2;
        $id = $slug;
        while (isset($this->taken[$id])) {
            $id = $slug . '-' . $next++;
        }
        $this->suffix[$slug] = $next;
        $this->taken[$id] = true;
        $heading->generatedId = $id;
    }

    private function reserveAuthored(TypedFrameBuilder $root): void
    {
        $stack = [$root];
        while ($stack !== []) {
            $item = array_pop($stack);
            if ($item instanceof TypedFrameBuilder) {
                $id = $item->frame->kind === Frame::INCLUDE ? null : $item->frame->attrs?->id;
                if ($id !== null) {
                    $this->taken[Utf8::repairIfNeeded($id)] = true;
                }
                array_push($stack, ...$item->children, ...$this->inlineOf($item));

                continue;
            }
            $this->reserveClosed($item);
        }
    }

    /**
     * Inline content closes before reservation so the ids authored on its nodes count (C2-R-010).
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function inlineOf(TypedFrameBuilder $builder): array
    {
        if (!$builder->holdsInline()) {
            return [];
        }
        $builder->inlineChildren ??= $this->leaves->plainInline($builder->frame, $builder->hardBreaks);

        return array_values(array_filter($builder->inlineChildren, static fn ($node): bool => $node instanceof Node));
    }

    private function reserveClosed(Node $root): void
    {
        foreach ((new NodeWalker($root))->walk() as $node) {
            if ($node->type() === NodeType::IncludeNode) {
                continue;
            }
            $attrs = get_object_vars($node)['attrs'] ?? null;
            if ($attrs instanceof Attributes && $attrs->id !== null) {
                $this->taken[$attrs->id] = true;
            }
        }
    }
}
