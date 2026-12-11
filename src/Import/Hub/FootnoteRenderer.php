<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Extension\Footnote\Node\FootnoteBackref;
use League\CommonMark\Extension\Footnote\Node\FootnoteContainer;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * GFM footnotes in the HTML of `cmark-gfm` and micromark, the shape the HTML importer reads as notes (C2-M-061), without
 * the pointer at the notes label, which C2-M-061 drops.
 *
 * @internal
 */
final class FootnoteRenderer implements NodeRendererInterface
{
    /**
     * @var array<string, string>
     */
    private const URI_COMPONENT = ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*'];

    /**
     * Keys a table cell references through an escaped pipe; they stay encoded, as a literal `|` would split the cell.
     *
     * @var array<string, true>
     */
    private array $cellKeys = [];

    /**
     * @var array<string, string>|null First source definition label by folded label.
     */
    private ?array $tableDefinitions = null;

    /**
     * @var array<string, string> Chosen output key by folded source label.
     */
    private array $tableKeys = [];

    /**
     * @var array<string, true> Keys already assigned to a definition.
     */
    private array $usedTableKeys = [];

    public function __construct(private Sink $sink)
    {
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if ($node instanceof FootnoteRef) {
            $reference = $node->getReference();
            $label = $reference->getLabel();
            $id = self::id($label);
            $call = $node->data->get('call', 1);
            $suffix = is_int($call) && $call > 1 ? '-' . $call : '';
            $cellLabel = $node->data->get('cellLabel', null);
            if (is_string($cellLabel) && str_contains($label, '|') && !str_contains($label, '\\|')) {
                // carve-js keys the note by the cell's label, percent-encoded as encodeURIComponent does.
                $this->cellKeys[self::key($label)] = true;
                $this->sink->noteLabels[self::key($label)] = $this->tableKey($label);
            }

            return '<sup><a href="#user-content-fn-' . $id . '" id="user-content-fnref-' . $id . $suffix
                . '" data-footnote-ref="">' . Sink::escape($reference->getTitle()) . '</a></sup>';
        }
        if ($node instanceof FootnoteBackref) {
            return '';
        }
        if ($node instanceof Footnote) {
            $label = $node->getReference()->getLabel();
            if (!isset($this->cellKeys[self::key($label)])) {
                $this->sink->noteLabels[self::key($label)] = $this->sink->spaceLabelRestore[$label] ?? $label;
            }

            return '<li id="user-content-fn-' . self::id($label) . "\">\n"
                . $childRenderer->renderNodes($node->children()) . "\n</li>";
        }
        if ($node instanceof FootnoteContainer) {
            return '<section data-footnotes="" class="footnotes"><h2 id="footnote-label" class="sr-only">Footnotes</h2>' . "\n<ol>\n"
                . $childRenderer->renderNodes($node->children()) . "\n</ol>\n</section>";
        }

        return '';
    }

    private function tableKey(string $label): string
    {
        $folded = GfmNotes::fold($label);
        if (isset($this->tableKeys[$folded])) {
            return $this->tableKeys[$folded];
        }
        if ($this->tableDefinitions === null) {
            $this->sink->gfmTableDefinitions ??= GfmTableNoteLabels::of($this->sink->markdownBody);
            $this->tableDefinitions = $this->sink->gfmTableDefinitions;
            foreach ($this->tableDefinitions as $definition) {
                $this->usedTableKeys[GfmNotes::fold($definition)] = true;
            }
        }
        $encoded = strtr(rawurlencode($label), self::URI_COMPONENT);
        $escaped = str_replace('|', '\\|', $label);
        foreach ([$encoded, $escaped] as $candidate) {
            if (!isset($this->usedTableKeys[GfmNotes::fold($candidate)])) {
                $this->usedTableKeys[GfmNotes::fold($candidate)] = true;

                return $this->tableKeys[$folded] = $candidate;
            }
        }
        for ($serial = 2;; $serial++) {
            $candidate = $encoded . '-' . $serial;
            if (isset($this->usedTableKeys[GfmNotes::fold($candidate)])) {
                continue;
            }
            $this->usedTableKeys[GfmNotes::fold($candidate)] = true;

            return $this->tableKeys[$folded] = $candidate;
        }
    }

    private static function id(string $label): string
    {
        return Sink::escape(self::key($label));
    }

    private static function key(string $label): string
    {
        return rawurlencode(mb_strtolower($label, 'UTF-8'));
    }
}
