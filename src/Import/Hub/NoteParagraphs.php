<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use MarkupCarve\Carve\Import\HubImporter;

/**
 * carve#7486: a tight item's paragraphs are written without tags and its notes render elsewhere, so a paragraph that
 * follows a paragraph and a note gets its own `<p>`. A paragraph of raw HTML alone gets one too.
 *
 * @internal
 */
final class NoteParagraphs implements NodeRendererInterface
{
    /**
     * @var string
     */
    private const SEPARATED = 'carveSeparated';

    public function __construct(private readonly ?GfmSemanticTags $tags)
    {
    }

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
        if (!$list instanceof ListBlock || !$list->isTight() || (!$node->data->has(self::SEPARATED) && !$this->isRawRun($node))) {
            return null;
        }

        return '<p ' . HubImporter::TIGHT_PARAGRAPH . '="">' . $childRenderer->renderNodes($node->children()) . '</p>';
    }

    /**
     * Whether `$node` holds raw HTML and nothing else but blanks. Without a `<p>` its spans would read as blocks.
     */
    private function isRawRun(Node $node): bool
    {
        $holdsRaw = false;
        foreach ($node->children() as $child) {
            if ($child instanceof HtmlInline && $this->tags?->holds($child) !== true) {
                $holdsRaw = true;
            } elseif (!$child instanceof Newline && !($child instanceof Text && trim($child->getLiteral(), " \t") === '')) {
                return false;
            }
        }

        return $holdsRaw;
    }
}
