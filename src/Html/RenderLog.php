<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use Throwable;

/**
 * The render-loss entries of one render (C2-H-132, C2-A-173).
 *
 * @internal
 */
final class RenderLog
{
    /**
     * @var array<array{code: string, severity: string, message: string, channel: string, file: string|null,
     *     node: \MarkupCarve\Carve\Node|null, slots: array<string, string|int>, field: string|null}>
     */
    public array $entries = [];

    /**
     * @var list<\MarkupCarve\Carve\Html\RenderLoss>
     */
    private array $losses = [];

    public ?Node $currentNode = null;

    /**
     * Entries held back until a loss of a later node in the same file is logged, keyed by file.
     *
     * @var array<string, \MarkupCarve\Carve\Html\HeldEntries>
     */
    private array $held = [];

    private int $heldCount = 0;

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
     *
     * @return void
     */
    public function loss(
        string $code,
        string $severity,
        array $slots = [],
        ?string $file = null,
        int $variant = 0,
        ?Node $node = null,
        ?string $field = null,
    ): void {
        if ($this->held !== [] && !$this->holding) {
            $this->releaseBefore($node ?? $this->currentNode);
        }
        $this->losses[] = new RenderLoss(
            $code,
            $severity,
            Message::fill($code, $slots, $variant),
            $file,
            $node ?? $this->currentNode,
            $slots,
            $field,
        );
    }

    public function count(): int
    {
        return count($this->losses);
    }

    public function hasLosses(): bool
    {
        return $this->losses !== [];
    }

    public function lastMessage(string $message): void
    {
        $last = array_key_last($this->losses);
        if ($last !== null) {
            $this->losses[$last]->message = $message;
        }
    }

    /**
     * @param array<string, true> $allowed
     */
    public function removeAllowed(array $allowed): void
    {
        if ($allowed === []) {
            return;
        }
        $this->losses = array_values(array_filter(
            $this->losses,
            static fn (RenderLoss $loss): bool => !isset($allowed[$loss->code]),
        ));
    }

    public function finish(): void
    {
        $this->entries = array_map(static fn (RenderLoss $loss): array => $loss->toLegacyEntry(), $this->losses);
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
                $this->losses[] = $item[2];
            }
        }
        $this->held = [];
    }

    private function releaseBefore(?Node $node): void
    {
        if ($node === null) {
            return;
        }
        $heap = $this->held[$node->file ?? ''] ?? null;
        while ($heap !== null && !$heap->isEmpty() && $heap->top()[0] < $node->start) {
            $this->losses[] = $heap->extract()[2];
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
