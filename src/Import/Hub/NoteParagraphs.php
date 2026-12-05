<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * carve#7486: a tight item's paragraphs are written without tags and its notes render elsewhere, so a paragraph that
 * follows a paragraph and a note gets its own `<p>`.
 *
 * @internal
 */
final class NoteParagraphs implements NodeRendererInterface
{
    /**
     * Marks a `<p>` that does not make its list loose.
     *
     * @var string
     */
    public const TIGHT = 'data-carve-import-tight';

    /**
     * @var string
     */
    private const SEPARATED = 'carveSeparated';

    public static function separate(ListItem $item): void
    {
        $paragraph = false;
        $note = false;
        foreach ($item->children() as $child) {
            if ($child instanceof Footnote) {
                $note = $paragraph;
            } elseif ($child instanceof Paragraph) {
                if ($note) {
                    $child->data->set(self::SEPARATED, true);
                }
                $paragraph = true;
            }
        }
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): ?string
    {
        $list = $node->parent()?->parent();
        if (!$node->data->has(self::SEPARATED) || !$list instanceof ListBlock || !$list->isTight()) {
            return null;
        }

        return '<p ' . self::TIGHT . '="">' . $childRenderer->renderNodes($node->children()) . '</p>';
    }
}
