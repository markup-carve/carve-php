<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * Text of a numbered caption as the renderer writes it for an xref title.
 *
 * @internal
 */
final readonly class CaptionTitleText
{
    public function __construct(private EngineOptions $options)
    {
    }

    public function of(Node $caption): string
    {
        $blocks = $caption->children ?? [];
        foreach ($blocks as $blockIndex => $block) {
            if (!isset(Node::INLINE_PARENTS[$block->type])) {
                continue;
            }
            foreach ($block->children ?? [] as $i => $inline) {
                if ($inline->type !== 'caption_number') {
                    continue;
                }
                $tail = $this->tail(array_slice($block->children ?? [], $i + 1));

                return implode(' ', array_filter([
                    $this->blocks(array_slice($blocks, 0, $blockIndex)),
                    $tail,
                    $this->blocks(array_slice($blocks, $blockIndex + 1)),
                ], static fn (string $part): bool => $part !== ''));
            }
        }

        return $this->blocks($blocks);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $inlines
     */
    private function tail(array $inlines): string
    {
        $text = PlainText::written($inlines, $this->options->smartTypography, $this->options->textQuotes());

        return preg_replace('/^\s*(?:(?![@#])[\p{Pd}\p{Po}])+\s*|^\s+/u', '', $text) ?? $text;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $blocks
     */
    private function blocks(array $blocks): string
    {
        $parts = [];
        $pending = array_reverse($blocks);
        while (($block = array_pop($pending)) instanceof Node) {
            if (isset(Node::INLINE_PARENTS[$block->type])) {
                $parts[] = PlainText::written($block->children ?? [], $this->options->smartTypography, $this->options->textQuotes());

                continue;
            }
            foreach (array_reverse($block->children ?? []) as $child) {
                $pending[] = $child;
            }
        }

        return implode(' ', $parts);
    }
}
