<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\ExportText;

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
     * The profile of the export, unless it admits everything: a node it does not admit is written as its text.
     */
    public ?TypedExportProfile $profile = null;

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

    /**
     * C2-N-098: the labels of the notes, where the document holds an included file.
     */
    public ?TypedNoteLabels $notes = null;

    /**
     * C2-N-098: the label written for each note label that GFM does not read as one of its own.
     *
     * @var array<string>
     */
    public array $gfmNoteLabels = [];

    /**
     * The numbers of the captions in the rows of the list tables, by the `spl_object_id` of their node: the resolution
     * numbers those of the fallback.
     *
     * @var array<int, int>
     */
    public array $rowCaptionNumbers = [];

    /**
     * The expansions the written `<abbr>` elements carry, by the key of their abbreviation.
     *
     * @var array<array<string, true>>
     */
    public array $expansions = [];

    public readonly TypedMarkdownNodes $nodes;

    public readonly TypedExportLosses $losses;

    private int $nextInlineNote = 1;

    private int $derivedLeft = ExportText::DERIVED_TEXT_BYTES;

    private bool $derivedReported = false;

    public function __construct()
    {
        $this->nodes = new TypedMarkdownNodes();
        $this->losses = new TypedExportLosses();
    }

    /**
     * Exporter::nested(): a supplied tree nested past the bound is refused.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function enter(): void
    {
        if ($this->depth >= ExportText::MAX_DEPTH) {
            throw new CarveOptionError('document', 'nested deeper than ' . ExportText::MAX_DEPTH . ' levels');
        }
        $this->depth++;
    }

    /**
     * Exporter::drawDerived(): takes `$text` from the budget of derived text. Past the budget the caller writes the plain
     * form, and the first such occurrence is reported.
     */
    public function derive(Node $node, string $text): bool
    {
        $cost = strlen($text);
        if ($cost <= $this->derivedLeft) {
            $this->derivedLeft -= $cost;

            return true;
        }
        if (!$this->derivedReported) {
            $this->derivedReported = true;
            $this->losses->record($node, 'derived-text-budget', 'Wrote an abbreviation or a cross-reference in its plain form: '
                . 'the derived text of this render reached its budget of ' . ExportText::DERIVED_TEXT_BYTES . ' bytes');
        }

        return false;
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
