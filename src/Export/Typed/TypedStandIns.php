<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Snippet\SlotRefusals;
use SplObjectStorage;

/**
 * Placement::standIn() for a readonly snippet expansion: the authored node a finding on each placed node is located
 * at. A copied node stands for the definition's node, the wrapper of a copy and the spelling of a refused use for the
 * authored use.
 *
 * @internal
 */
final class TypedStandIns
{
    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private SplObjectStorage $authored;

    /**
     * Each use the expansion wrote as its spelling, in the order the engine's expansion meets it.
     *
     * @var array<\MarkupCarve\Carve\Export\Typed\TypedSnippetRefusal>
     */
    public array $refusals = [];

    public readonly SlotRefusals $slots;

    public function __construct()
    {
        $this->slots = new SlotRefusals();
        $this->authored = new SplObjectStorage();
    }

    /**
     * Records a refused use, once for the slots and the fallback of an extension. A use in the value of a snippet has
     * the position of the use that brought it in.
     */
    public function refuse(TypedSnippetRefusal $refusal, ?Position $pos, bool $inFallback): void
    {
        $pos = $refusal->authored->pos ?? $pos;
        if (!$this->slots->repeats($pos->startOffset ?? -1, $pos->endOffset ?? -1, $refusal->message ?? '', $inFallback)) {
            $this->refusals[] = $refusal;
        }
    }

    public function set(Node|InlineContent $placed, Node|InlineContent $authored): void
    {
        if ($placed instanceof Node && $authored instanceof Node) {
            $this->authored[$placed] = $authored;
        }
    }

    /**
     * A node rebuilt from a placed one stands for what that one stands for.
     */
    public function carry(Node|InlineContent $from, Node|InlineContent $to): void
    {
        if ($from instanceof Node && $to instanceof Node && isset($this->authored[$from])) {
            $this->authored[$to] = $this->authored[$from];
        }
    }

    /**
     * The authored node `$node` stands for, or `$node` itself.
     */
    public function of(Node|InlineContent $node): Node|InlineContent
    {
        return $node instanceof Node && isset($this->authored[$node]) ? $this->authored[$node] : $node;
    }

    public function isEmpty(): bool
    {
        return count($this->authored) === 0;
    }

    /**
     * @return \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    public function all(): SplObjectStorage
    {
        return $this->authored;
    }
}
