<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Json\DeepJson;

/**
 * The caption and the label of a list-table extension, which its fallback does not hold.
 *
 * @internal
 */
final readonly class TypedListTableTitle
{
    /**
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function caption(BlockExtension $node): array
    {
        $caption = $this->isListTable($node) ? $node->slots->items['caption'] ?? [] : [];

        return array_values(array_filter($caption, static fn (object $inline): bool => $inline instanceof InlineContent));
    }

    public function label(BlockExtension $node): ?string
    {
        if ($node->props === null || !$this->isListTable($node)) {
            return null;
        }
        $props = DeepJson::decode($node->props->json, true);

        return is_array($props) && is_string($props['label'] ?? null) ? $props['label'] : null;
    }

    private function isListTable(BlockExtension $node): bool
    {
        return $node->name === 'carve.listTable' && $node->version === '1';
    }
}
