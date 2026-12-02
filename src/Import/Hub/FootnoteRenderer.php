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

    public function __construct(private Sink $sink)
    {
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if ($node instanceof FootnoteRef) {
            $reference = $node->getReference();
            $id = self::id(explode('__', $reference->getLabel())[0]);
            $suffix = str_contains($reference->getLabel(), '__') ? '-' . explode('__', $reference->getLabel())[1] : '';
            $cellLabel = $node->data->get('cellLabel', null);
            $label = explode('__', $reference->getLabel())[0];
            if (is_string($cellLabel) && str_contains($label, '|') && !str_contains($label, '\\|')) {
                // carve-js keys the note by the cell's label, percent-encoded as encodeURIComponent does.
                $this->cellKeys[self::key($label)] = true;
                $this->sink->noteLabels[self::key($label)] = strtr(rawurlencode($cellLabel), self::URI_COMPONENT);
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
                $this->sink->noteLabels[self::key($label)] = $label;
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

    private static function id(string $label): string
    {
        return Sink::escape(self::key($label));
    }

    private static function key(string $label): string
    {
        return rawurlencode(mb_strtolower($label, 'UTF-8'));
    }
}
