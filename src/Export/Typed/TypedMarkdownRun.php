<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Export\Exporter;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;

/**
 * The state one readonly Markdown export shares between its block and inline writers (Exporter's for the engine path).
 *
 * @internal
 */
final class TypedMarkdownRun
{
    /**
     * Exporter::nested(): blocks and inline lists nest this deep at most.
     */
    public int $depth = 0;

    public int $linkDepth = 0;

    /**
     * Whether any text could open a GFM autolink, so a document without one skips the line views.
     */
    public bool $autolinkCandidates = false;

    /**
     * The definitions of inline footnotes by the `spl_object_id` of their node.
     *
     * @var array<int, array{key: string, definition: string}>
     */
    public array $inlineNotes = [];

    /**
     * The footnote keys of definitions and references, which an inline footnote's number skips.
     *
     * @var array<int|string, true>
     */
    public array $reservedNoteKeys = [];

    public readonly TypedMarkdownNodes $nodes;

    private int $nextInlineNote = 1;

    private int $derivedLeft = Exporter::DERIVED_TEXT_BYTES;

    public function __construct()
    {
        $this->nodes = new TypedMarkdownNodes();
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function enter(): void
    {
        if ($this->depth >= Exporter::MAX_DEPTH) {
            throw new UnsupportedNode();
        }
        $this->depth++;
    }

    /**
     * Exporter::drawDerived(): running over the budget records a loss, which the engine path reports.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function derive(string $text): void
    {
        if (strlen($text) > $this->derivedLeft) {
            throw new UnsupportedNode();
        }
        $this->derivedLeft -= strlen($text);
    }

    public function nextInlineNoteKey(): string
    {
        while (isset($this->reservedNoteKeys[$this->nextInlineNote])) {
            $this->nextInlineNote++;
        }
        $key = (string)$this->nextInlineNote++;
        $this->reservedNoteKeys[$key] = true;

        return $key;
    }
}
