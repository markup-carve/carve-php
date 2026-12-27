<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Extension\Output\Attribute;

/**
 * The attributes of the element a diagram fence renders.
 *
 * @internal
 */
final class FenceAttributes
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     * @param string $cssClass
     * @param string $label The accessible name where the author gives none; `''` writes none.
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    public static function of(TypedNode $node, RenderHost $host, string $cssClass, string $label): array
    {
        if (!$node instanceof BlockExtension) {
            return [];
        }
        $title = $node->source?->title;
        if ($title === null || AuthorAttrs::value($node->attrs, 'title') !== null) {
            return $host->attributes(self::named($node, $cssClass, $label, false), AttributeMode::Block);
        }

        // The source title is plain text. Place it through the host, then fill its value without URL filtering.
        return array_map(
            static fn (Attribute $a): Attribute => $a->name === 'title' && $a->value === '' ? new Attribute('title', $title) : $a,
            $host->attributes(self::named($node, $cssClass, $label, true), AttributeMode::Block),
        );
    }

    /**
     * The css class ahead of the author's classes; `role="img"` never without a name, the author's own winning. A
     * source title the author did not set comes first, written empty for `of()` to fill.
     */
    private static function named(BlockExtension $node, string $cssClass, string $label, bool $title): BlockExtension
    {
        $attrs = $node->attrs;
        $name = AuthorAttrs::value($attrs, 'aria-label');
        $nameIds = AuthorAttrs::value($attrs, 'aria-labelledby');
        $pairs = $title ? [['title', '']] : [];
        $pairs = [...$pairs, ...$attrs->keyValues ?? []];
        if (AuthorAttrs::value($attrs, 'role') === null && ($label !== '' || trim($name . $nameIds) !== '')) {
            $pairs[] = ['role', 'img'];
        }
        if ($label !== '' && $name === null && $nameIds === null) {
            $pairs[] = ['aria-label', $label];
        }

        return $node->withAttrs(new Attributes($attrs?->id, [$cssClass, ...$attrs->classes ?? []], $pairs === [] ? null : $pairs));
    }
}
