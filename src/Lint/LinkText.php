<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\Xref;

/**
 * What a reader sees of the children of a link.
 *
 * @internal
 */
final class LinkText
{
    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public static function shown(array $nodes): string
    {
        $text = '';
        foreach ($nodes as $node) {
            if (!$node instanceof Node || self::isSilent($node)) {
                continue;
            }
            $children = self::children($node);
            $text .= $children === [] && !$node instanceof InlineExtension ? DataModel::plain([$node]) : self::shown($children);
        }

        return $text;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public static function holdsImage(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Image) {
                return true;
            }
            if ($node instanceof Ruby) {
                foreach ($node->pairs as $pair) {
                    if (self::holdsImage($pair->base) || self::holdsImage($pair->annotation)) {
                        return true;
                    }
                }
            } elseif ($node instanceof Node && self::holdsImage(self::children($node))) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-X-032: a lint has no renderer, so the content of a claimed extension is its fallback.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent>
     */
    private static function children(Node $node): array
    {
        if ($node instanceof InlineExtension && str_contains($node->name, '.')) {
            return $node->fallback ?? [];
        }

        return Support::kids($node);
    }

    /**
     * C2-H-143: the nodes with children that give no text.
     */
    private static function isSilent(Node $node): bool
    {
        return $node instanceof InlineFootnote || $node instanceof Xref || $node instanceof CriticComment
            || $node instanceof CitationGroup || ($node instanceof InlineExtension && $node->name === 'index');
    }
}
