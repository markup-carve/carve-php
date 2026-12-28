<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Node;
use League\CommonMark\Reference\ReferenceMapInterface;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Internal engine type.
 *
 * @internal
 */
final class GfmAbbreviationRenderer implements NodeRendererInterface
{
    /**
     * @var string
     */
    public const PENDING = '<template data-carve-abbreviations-pending>';

    /**
     * Normalize the expansions once the Markdown tree is gone: each normalization leaves cyclic garbage, and a cycle
     * collection run while the tree is alive walks the whole tree, which made long definition lists superlinear.
     */
    public static function normalizePending(string $html, ?ReferenceMapInterface $references): string
    {
        if (!str_contains($html, self::PENDING)) {
            return $html;
        }
        gc_collect_cycles();
        $pattern = '/' . preg_quote(self::PENDING, '/') . '([^<]*)<\/template>/';

        return preg_replace_callback($pattern, static function (array $match) use ($references): string {
            $source = GfmAbbreviationExpansion::normalize(htmlspecialchars_decode($match[1], ENT_COMPAT), $references);

            return '<template data-carve-abbreviations>' . Sink::escape($source) . '</template>';
        }, $html) ?? $html;
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        $source = $node instanceof GfmAbbreviation ? $node->source : '';

        return self::PENDING . Sink::escape($source) . '</template>';
    }
}
