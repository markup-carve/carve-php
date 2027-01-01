<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Extension\Output\InvalidOutput;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Snippet\Placement;
use Throwable;
use WeakMap;

/**
 * The render-loss entries of one render (C2-H-132, C2-A-173).
 *
 * @internal
 */
final class RenderLog
{
    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\DiagnosticCode> The losses that the attributes and the destination of a node give.
     */
    private const OF_ATTRIBUTES = [DiagnosticCode::CarrierAttributeDropped, DiagnosticCode::DestinationDenied];

    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\DiagnosticCode> The losses of an extension node itself, which stand in front
     *     of those of its attributes (C2-H-205).
     */
    private const OF_EXTENSION = [DiagnosticCode::ExtensionFallbackRendered, DiagnosticCode::ExtensionRendererFailed];

    /**
     * @var array<array{code: string, severity: string, message: string, channel: string, file: string|null,
     *     node: \MarkupCarve\Carve\Node|null, slots: array<string, string|int>, field: string|null, released: bool}>
     */
    public array $entries = [];

    /**
     * @var list<\MarkupCarve\Carve\Html\RenderLoss>
     */
    public array $losses = [];

    /**
     * C2-X-092: how many host renderer calls may run inside each other.
     *
     * @var int
     */
    private const MAX_RENDERERS = 256;

    public ?Node $currentNode = null;

    /**
     * @var list<object> The nodes whose host renderer calls run inside each other now, through the `content` nodes of their output.
     */
    private array $renderers = [];

    /**
     * @var \WeakMap<object, true>|null The nodes that reached the limit in the outermost call that runs now.
     */
    private ?WeakMap $exhausted = null;

    /**
     * The readonly node being written, in a render of readonly nodes that reports or counts its losses.
     */
    public ?TypedNode $currentTyped = null;

    /**
     * Set when the losses of a render of readonly nodes are reported or counted; otherwise it keeps no current node
     * and logs none of its own losses.
     */
    public bool $tracking = false;

    /**
     * Readonly nodes written in place of a node of the tree (a block image with its paragraph's attributes), each
     * with the node it stands for.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>|null
     */
    public ?WeakMap $standIns = null;

    /**
     * Entries held back until a loss of a later node in the same file is logged, keyed by file.
     *
     * @var array<string, \MarkupCarve\Carve\Html\HeldEntries>
     */
    private array $held = [];

    private int $heldCount = 0;

    /**
     * The use whose copy is being written, the outermost one: a held entry is released by its place, not by the
     * place of the definition.
     */
    public ?Node $use = null;

    /**
     * The same in a render of readonly nodes.
     */
    public ?SnippetUse $typedUse = null;

    /**
     * Set while the entries about to be held are logged, so they release nothing.
     */
    public bool $holding = false;

    /**
     * C2-H-052: raw HTML was escaped in this render.
     */
    public bool $escapedRaw = false;

    /**
     * An error that refused the whole render (C2-H-163 `max_length`), or null.
     */
    public ?string $error = null;

    /**
     * @param string $code
     * @param string $severity
     * @param array<string, string|int> $slots The slots of the catalog message.
     * @param string|null $file
     * @param int $variant
     * @param \MarkupCarve\Carve\Node|null $node
     * @param string|null $field The field named by a loss on a supplied tree (C2-W-138).
     * @param \MarkupCarve\Carve\Ast\Node|null $at The readonly node, when not the one being written.
     *
     * @return void
     */
    public function loss(
        RecordCode|string $code,
        string $severity,
        array $slots = [],
        ?string $file = null,
        int $variant = 0,
        ?Node $node = null,
        ?string $field = null,
        ?TypedNode $at = null,
    ): void {
        $code = $code instanceof RecordCode ? $code->value : $code;
        if ($this->held !== [] && !$this->holding) {
            $typed = $node === null && $this->currentNode === null ? $at ?? $this->currentTyped : null;
            $typed === null
                ? $this->releaseBefore($this->use ?? $node ?? $this->currentNode)
                : $this->releaseBeforeTyped($this->typedUse ?? $typed);
        }
        $this->losses[] = new RenderLoss(
            $code,
            $severity,
            Message::fill($code, $slots, $variant),
            $file,
            $node ?? $this->currentNode,
            $slots,
            $field,
            $this->standIns === null ? $at ?? $this->currentTyped : $this->typedOf($at ?? $this->currentTyped),
        );
    }

    /**
     * Ends the scope of `$node`, whose losses start at `$from`. C2-H-205: an attribute of the node stands in front of the
     * losses of its content, whichever of the two the renderer builds first. The callers open and close a scope in
     * place and call this only where two losses can be in the wrong order, because a call per node is measurable.
     */
    public function attributesFirst(TypedNode $node, int $from): void
    {
        if ($node instanceof SnippetUse) {
            // The scope of the paragraph or the span written for it has ordered them.
            return;
        }
        $node = $this->typedOf($node);
        $before = [];
        $own = [];
        $others = [];
        foreach (array_slice($this->losses, $from) as $loss) {
            if ($loss->at === $node && in_array(DiagnosticCode::tryFrom($loss->code), self::OF_ATTRIBUTES, true)) {
                $own[] = $loss;
            } elseif (
                ($loss->at === $node && $this->ofExtension($loss->code))
                || ($loss->released && $this->standsBefore($loss->at, $this->typedUse ?? $node))
            ) {
                $before[] = $loss;
            } else {
                $others[] = $loss;
            }
        }
        if ($own !== [] && $others !== []) {
            // Only the end is replaced: a splice copies the whole log for each node.
            for ($left = count($this->losses) - $from; $left > 0; $left--) {
                array_pop($this->losses);
            }
            array_push($this->losses, ...$before, ...$own, ...$others);
        }
    }

    public function ofExtension(string $code): bool
    {
        return in_array(DiagnosticCode::tryFrom($code), self::OF_EXTENSION, true);
    }

    /**
     * Whether `$other` is authored before `$node`, which orders an earlier sibling whose held loss `$node` released.
     */
    private function standsBefore(?TypedNode $other, ?TypedNode $node): bool
    {
        $pos = $this->posOf($node);
        $place = $this->posOf($other);

        return $pos !== null && $place !== null && $place->file === $pos->file && $place->startOffset < $pos->startOffset;
    }

    private function posOf(?TypedNode $node): ?Position
    {
        $pos = $node->pos ?? null;

        return $pos instanceof Position ? $pos : null;
    }

    private function typedOf(?TypedNode $node): ?TypedNode
    {
        return $node === null ? null : $this->standIns[$node] ?? $node;
    }

    /**
     * Writes `$copy` in place of `$original`: a loss on the copy names the original.
     */
    public function standIn(TypedNode $copy, TypedNode $original): void
    {
        $this->standIns ??= new WeakMap();
        $this->standIns[$copy] = $original;
    }

    /**
     * The losses logged so far, in order, before `finish()`.
     *
     * @return list<\MarkupCarve\Carve\Html\RenderLoss>
     */
    public function losses(): array
    {
        return $this->losses;
    }

    public function count(): int
    {
        return count($this->losses);
    }

    public function lastMessage(string $message): void
    {
        $last = array_key_last($this->losses);
        if ($last !== null) {
            $this->losses[$last]->message = $message;
        }
    }

    public function finish(): void
    {
        foreach ($this->losses as $loss) {
            $this->entries[] = [
                'code' => $loss->code,
                'severity' => $loss->severity,
                'message' => $loss->message,
                'channel' => Channel::RenderLoss->value,
                'file' => $loss->file,
                'node' => $loss->node,
                'slots' => $loss->slots,
                'field' => $loss->field,
                'released' => $loss->released,
            ];
        }
        $this->losses = [];
    }

    /**
     * Moves the entries logged since `$from` into the held entries, to be put back in source order.
     *
     * @param int $from
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    public function hold(int $from, Node $node): void
    {
        foreach (array_splice($this->losses, $from) as $entry) {
            $this->held[$node->file ?? ''] ??= new HeldEntries();
            $this->held[$node->file ?? '']->insert([$node->start, $this->heldCount++, $entry]);
        }
    }

    /**
     * Logs every held entry that is still waiting.
     *
     * @return void
     */
    public function releaseAll(): void
    {
        foreach ($this->held as $heap) {
            foreach ($heap as $item) {
                $this->release($item[2]);
            }
        }
        $this->held = [];
    }

    /**
     * hold() for the losses of a readonly node, which `$pos` places in its file.
     */
    public function holdTyped(int $from, Position $pos): void
    {
        foreach (array_splice($this->losses, $from) as $entry) {
            $this->held[$pos->file ?? ''] ??= new HeldEntries();
            $this->held[$pos->file ?? '']->insert([$pos->startOffset, $this->heldCount++, $entry]);
        }
    }

    /**
     * Whether `$node` starts the copy of a use outside every other copy; the caller resets `use` behind it. Only a
     * render with a profile holds entries, so no other render asks.
     */
    public function entersUse(Node $node): bool
    {
        if ($this->use !== null) {
            return false;
        }
        $this->use = (new Placement())->useOf($node);

        return $this->use !== null;
    }

    private function release(RenderLoss $loss): void
    {
        $loss->released = true;
        $this->losses[] = $loss;
    }

    private function releaseBeforeTyped(TypedNode $node): void
    {
        $pos = $this->posOf($node);
        if ($pos === null) {
            return;
        }
        $heap = $this->held[$pos->file ?? ''] ?? null;
        while ($heap !== null && !$heap->isEmpty() && $heap->top()[0] < $pos->startOffset) {
            $this->release($heap->extract()[2]);
        }
    }

    private function releaseBefore(?Node $node): void
    {
        if ($node === null) {
            return;
        }
        $node = (new Placement())->useOf($node) ?? $node;
        $heap = $this->held[$node->file ?? ''] ?? null;
        while ($heap !== null && !$heap->isEmpty() && $heap->top()[0] < $node->start) {
            $this->release($heap->extract()[2]);
        }
    }

    /**
     * Counts a host renderer call; `leaveRenderer()` follows it, also where this throws. A node that reached the limit is not
     * called again inside its own call: a renderer that returns it twice would double the calls at every level.
     *
     * @param object $node
     *
     * @throws \MarkupCarve\Carve\Extension\Output\InvalidOutput
     */
    public function enterRenderer(object $node): void
    {
        $refused = count($this->renderers) >= self::MAX_RENDERERS
            || isset($this->exhausted[$node]) && in_array($node, $this->renderers, true);
        $this->renderers[] = $node;
        if ($refused) {
            $this->exhausted ??= new WeakMap();
            $this->exhausted[$node] = true;

            throw new InvalidOutput('renderer calls nested deeper than ' . self::MAX_RENDERERS);
        }
    }

    public function leaveRenderer(): void
    {
        array_pop($this->renderers);
        if ($this->renderers === []) {
            $this->exhausted = null;
        }
    }

    public function rendererFailed(Node $node, Throwable $error): void
    {
        $name = PlainText::str($node->f['name'] ?? '');
        $this->loss('extension-renderer-failed', 'warning', ['name' => $name], node: $node);
        $this->lastMessage('the extension ' . $name
            . ' renderer failed: ' . $error->getMessage() . '; its fallback is written unresolved');
    }
}
