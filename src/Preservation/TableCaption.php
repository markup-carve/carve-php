<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Node;

/**
 * Which caption blocks the HTML writer shows, and the one paragraph it writes inline in `<caption>`.
 *
 * @internal
 */
final class TableCaption
{
    /**
     * @var array<string, true>
     */
    private const HIDDEN = [
        'comment' => true,
        'frontmatter' => true,
        'footnote' => true,
        'link_reference_definition' => true,
        'abbreviation_def' => true,
        'snippet_definition' => true,
        'citation_definition' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const SILENT_INLINES = ['comment' => true, 'soft_break' => true, 'hard_break' => true];

    public static function visible(Node $node): bool
    {
        if (isset(self::HIDDEN[$node->type])) {
            return false;
        }
        if ($node->type !== 'paragraph') {
            return true;
        }
        $children = $node->children ?? [];
        $comment = false;
        $content = false;
        foreach ($children as $child) {
            $comment = $comment || $child->type === 'comment';
            $content = $content || !isset(self::SILENT_INLINES[$child->type]);
        }

        return $children !== [] && (!$comment || $content);
    }

    /**
     * The single visible paragraph of a caption, unless it is a captioned or bare image paragraph.
     */
    public static function inlineParagraph(Node $caption): ?Node
    {
        $single = null;
        foreach ($caption->children ?? [] as $child) {
            if (self::visible($child)) {
                if ($single !== null) {
                    return null;
                }
                $single = $child;
            }
        }
        if ($single === null || $single->type !== 'paragraph' || isset($single->f['caption']) || self::bareImage($single)) {
            return null;
        }

        return $single;
    }

    private static function bareImage(Node $paragraph): bool
    {
        if (($paragraph->f['role'] ?? null) !== 'image' || isset($paragraph->f['dir'])) {
            return false;
        }
        foreach ($paragraph->children ?? [] as $child) {
            if ($child->type === 'image' && (!isset($child->f['key']) || isset($child->f['src']))) {
                return true;
            }
        }

        return false;
    }
}
