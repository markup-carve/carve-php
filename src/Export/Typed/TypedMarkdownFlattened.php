<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Export\MarkdownSyntax;
use MarkupCarve\Carve\Html\Typed\TypedIncludeText;

/**
 * What Markdown has no form for, written as Markdown writes it and reported as a loss: captions, raw blocks and
 * unexpanded includes.
 *
 * @internal
 */
final class TypedMarkdownFlattened
{
    /**
     * Inside a block quote, which keeps its authored empty lines after raw HTML, as the 0.1 exporter did.
     */
    public int $quoteDepth = 0;

    public function __construct(
        private TypedMarkdownExport $blocks,
        private TypedMarkdownInlines $inline,
        private TypedMarkdownRun $run,
        private TypedMarkdownCarriers $carriers,
    ) {
    }

    /**
     * Markdown::captioned(): the host with its caption after it as a protected paragraph line.
     */
    public function captioned(Node $host, string $written, ?Caption $caption, string $separator): string
    {
        if ($caption === null) {
            return $written;
        }
        $this->run->losses->record($host, 'markdown-caption-flattened', 'Flattened a caption in Markdown');

        // CARVE-P11-025: the flattened caption starts a line, so it is protected like a paragraph line.
        $text = MarkdownSyntax::protectLine($this->captionText($caption), true);

        return MarkdownSyntax::trimEndSpace($written) . ($text === '' ? '' : $separator . $text) . "\n\n";
    }

    /**
     * Markdown::captionText(): the caption's blocks on one line.
     */
    public function captionText(Caption $caption): string
    {
        $this->inline->singleLine++;
        try {
            $parts = [];
            foreach ($caption->children as $child) {
                $parts[] = $child instanceof Paragraph
                    ? $this->inline->inlines($child->children) : MarkdownSyntax::trimSpace($this->blocks->blocks([$child]));
            }
        } finally {
            $this->inline->singleLine--;
        }

        return MarkdownSyntax::trimSpace(implode(' ', $parts));
    }

    /**
     * Markdown::carriedFigure(): a figure group's panels between the carrier comments of `roundtrip`, then its caption.
     */
    public function carriedFigure(FigureGroup $node): string
    {
        $markers = $this->carriers->markers($node);
        if ($markers === null) {
            $this->flattenedInAdmonition($node);

            return $this->figureGroup($node);
        }
        $this->carriers->depth++;
        try {
            $body = $this->panels($node);
        } finally {
            $this->carriers->depth--;
        }

        return $markers[0] . $body . $markers[1] . $this->groupCaption($node);
    }

    /**
     * Markdown::carriedLineBlock(): the lines of a line block between the carrier comments of `roundtrip`.
     */
    public function carriedLineBlock(LineBlock $node, string $body): string
    {
        $markers = $this->carriers->markers($node);
        if ($markers === null) {
            $this->flattenedInAdmonition($node);
        }

        return $markers === null ? $body : $markers[0] . $body . $markers[1];
    }

    /**
     * A container inside a carried admonition is not carried, and loses its own container.
     */
    private function flattenedInAdmonition(Node $node): void
    {
        if ($this->carriers->admonitionDepth > 0) {
            $this->run->losses->record($node, 'markdown-container-flattened', 'Flattened a container in Markdown');
        }
    }

    /**
     * Markdown::figureGroup(): its panels one after another, then its caption in bold.
     */
    private function figureGroup(FigureGroup $node): string
    {
        return $this->panels($node) . $this->groupCaption($node);
    }

    private function panels(FigureGroup $node): string
    {
        $out = '';
        foreach ($node->children as $child) {
            $out .= $this->panel($child);
        }

        return $out;
    }

    private function groupCaption(FigureGroup $node): string
    {
        $out = '';
        if ($node->caption !== null) {
            $this->run->losses->record($node, 'markdown-caption-flattened', 'Flattened a caption in Markdown');
            $out .= MarkdownSyntax::strongLine($this->captionText($node->caption));
        }

        return $out;
    }

    /**
     * Markdown::panel(): the host, then its caption emphasized, subordinate to the group's bold one.
     */
    private function panel(BlockContent $node): string
    {
        $caption = $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote ? $node->caption : null;
        if ($caption === null) {
            return $this->blocks->block($node);
        }
        $this->run->losses->record($node, 'markdown-caption-flattened', 'Flattened a caption in Markdown');
        $text = MarkdownSyntax::trimSpace(MarkdownSyntax::delimited($this->captionText($caption), '*', 'em'));
        $host = $node->withCaption(null);
        $this->run->losses->copied($host, $node);

        return $this->blocks->block($host) . ($text === '' ? '' : $text . "\n\n");
    }

    /**
     * Markdown::rawBlock(): raw HTML escaped, any other format dropped.
     */
    public function rawBlock(RawBlock $node): string
    {
        if ($node->format !== 'html') {
            $this->run->losses->record(
                $node,
                'raw-format-dropped',
                'Dropped block raw format "' . $node->format . '" while rendering markdown',
            );

            return '';
        }
        $this->run->losses->record($node, 'raw-html-escaped', 'Escaped raw HTML in Markdown');
        $value = preg_replace('/^(?:[ \t]*\n)+/', '', $node->value) ?? $node->value;
        $text = MarkdownSyntax::rawParagraphs(MarkdownSyntax::escapeRawHtml($value));
        if ($this->quoteDepth > 0) {
            $text = str_ends_with($text, "\n") ? substr($text, 0, -1) : $text;
        } else {
            $text = rtrim($text, " \t\n");
        }

        return $text === '' ? '' : $text . "\n\n";
    }

    /**
     * C2-H-133: an include that was not expanded is written as its source line, and reported.
     */
    public function unexpandedInclude(IncludeNode $node): string
    {
        $text = new TypedIncludeText();
        $this->run->losses->record(
            $node,
            'include-unresolved',
            Message::fill('include-unresolved', ['path' => $text->shownPath($node)]),
        );
        $written = MarkdownSyntax::paragraphText(MarkdownSyntax::escapeText($text->text($node))) . "\n\n";

        return $this->captioned($node, $written, $node->caption, "\n");
    }
}
