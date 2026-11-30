<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * Raw HTML of Markdown stays raw, as the 0.1 importer kept it: a block behind a placeholder, inline HTML as `data-carve-raw`.
 */
final class RawHtmlRenderer implements NodeRendererInterface
{
    public function __construct(private Sink $sink)
    {
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if ($node instanceof HtmlBlock) {
            return $this->sink->rawBlock('html', $node->getLiteral());
        }

        return Sink::rawInline('html', $node instanceof HtmlInline ? $this->trimmedSpan($node->getLiteral()) : '');
    }

    /**
     * carve#2804: a raw span cannot end a content line in whitespace, so the span keeps its text without it.
     */
    private function trimmedSpan(string $value): string
    {
        if (!str_contains($value, " \n") && !str_contains($value, "\t\n") && preg_match('/[ \t]\r/', $value) !== 1) {
            return $value;
        }

        return preg_replace_callback('/[ \t]+(?=\r\n?|\n)/', function (): string {
            $this->sink->losses[] = new Diagnostic(
                'raw-span-whitespace-trimmed',
                'warning',
                'render-loss',
                'A raw span ends a content line in whitespace, which Carve drops; the whitespace did not reach the converted source',
                foreignType: 'htmlText',
            );

            return '';
        }, $value) ?? $value;
    }
}
