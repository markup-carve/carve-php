<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Export\Typed\TypedListTableTitle;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Resolve\NumberedSlots;
use WeakMap;

/**
 * C2-X-032: the one view of an extension node that the walks of a render visit, as `Walk::extensionView()` gives it:
 * its children, named slots and the caption of a claimed fence when a renderer is registered for it or for the
 * extension node whose slots hold it, and its fallback otherwise.
 *
 * @internal
 */
final class TypedExtensionView
{
    /**
     * The named slots of each declared extension, in structural walk order.
     *
     * @var array<string, list<string>>
     */
    private array $declaredSlots = [];

    public function declare(Document $doc): void
    {
        $this->declaredSlots = [];
        foreach ($doc->extensions ?? [] as $extension) {
            $this->declaredSlots[$extension->name] = $extension->slots;
        }
    }

    /**
     * The nodes of a slot of an extension node walked through its slots; they are walked through their slots too.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $slotKids;

    /**
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered The registered renderers by name and version.
     * @param bool $captions Walk the caption of a claimed list table with its fallback, which does not hold it.
     */
    public function __construct(private readonly array $rendered, private readonly bool $captions = false)
    {
        $this->slotKids = new WeakMap();
    }

    public function renderer(BlockExtension|InlineExtension $node): ?NodeRenderer
    {
        return $this->rendered[$node->name . "\0" . ($node->version ?? '')] ?? null;
    }

    /**
     * @return array<object>
     */
    public function kids(BlockExtension|InlineExtension $node): array
    {
        $caption = $node instanceof BlockExtension ? $this->captionedFence($node)?->caption : null;
        if ($caption === null && !isset($this->slotKids[$node]) && $this->renderer($node) === null) {
            $title = $this->captions && $node instanceof BlockExtension ? (new TypedListTableTitle())->caption($node) : [];

            return [...$title, ...$node->fallback ?? []];
        }
        $out = $node->children;
        $items = $node->slots->items ?? [];
        $order = new NumberedSlots($node->name, $node->version ?? '');
        foreach ($order->order($this->declaredSlots[$node->name] ?? array_keys($items)) as $name) {
            $list = $items[$name] ?? [];
            foreach ($list as $kid) {
                $this->slotKids[$kid] = true;
                $out[] = $kid;
            }
        }
        if ($caption instanceof Caption) {
            $out[] = $caption;
        }

        return $out;
    }

    /**
     * `ClaimedFence::captioned()`: the captioned code block that is the whole fallback of an extension node a fence
     * claim made.
     */
    public function captionedFence(BlockExtension $node): ?CodeBlock
    {
        $fallback = $node->fallback;
        $fence = count($fallback) === 1 ? $fallback[0] : null;
        if (!$fence instanceof CodeBlock || $fence->caption === null) {
            return null;
        }
        $source = $node->source;
        if ($source !== null ? $source->form !== BlockExtensionForm::Fence : $node->children !== [] || $node->slots !== null) {
            return null;
        }

        return $fence;
    }

    /**
     * The lists of `$node` a walk did not enter: its fallback where it was walked through its children and slots, else
     * those two. A captioned fence is walked through both, and a node with no fallback through its children and slots.
     *
     * @return list<\MarkupCarve\Carve\Ast\ChildSlot>
     */
    public function unwalked(BlockExtension|InlineExtension $node): array
    {
        if ($node->fallback === null || $node instanceof BlockExtension && $this->captionedFence($node)?->caption !== null) {
            return [];
        }
        if (isset($this->slotKids[$node]) || $this->renderer($node) !== null) {
            return [ChildSlot::Fallback];
        }

        return [ChildSlot::Children, ChildSlot::Slots];
    }

    /**
     * Whether a renderer is registered for an extension node of the tree that holds children or slots, the view a
     * parse leaves unresolved.
     */
    public function rendersAny(Node $tree): bool
    {
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if (
                ($node instanceof BlockExtension || $node instanceof InlineExtension)
                && ($node->children !== [] || $node->slots !== null)
                && $this->renderer($node) !== null
            ) {
                return true;
            }
        }

        return false;
    }

    public function isSlotKid(Node $node): bool
    {
        return isset($this->slotKids[$node]);
    }
}
