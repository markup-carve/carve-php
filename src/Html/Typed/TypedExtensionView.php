<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\NodeRenderer;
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
     * The nodes of a slot of an extension node walked through its slots; they are walked through their slots too.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $slotKids;

    /**
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered The registered renderers by name and version.
     */
    public function __construct(private readonly array $rendered)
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
            return $node->fallback ?? [];
        }
        $out = $node->children;
        foreach ($node->slots->items ?? [] as $list) {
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

    public function isSlotKid(Node $node): bool
    {
        return isset($this->slotKids[$node]);
    }
}
