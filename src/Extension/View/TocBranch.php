<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\OrderedDelimiter;
use MarkupCarve\Carve\Ast\Enum\OrderedStyle;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use function count;

/**
 * One list of a table of contents while it is built: its links, and the lists nested under each.
 *
 * @internal
 */
final class TocBranch
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\Link>
     */
    private array $links = [];

    /**
     * The lists nested under each link, by its place.
     *
     * @var array<int, list<\MarkupCarve\Carve\Extension\View\TocBranch>>
     */
    private array $nested = [];

    public function add(Link $link): void
    {
        $this->links[] = $link;
    }

    public function isEmpty(): bool
    {
        return $this->links === [];
    }

    /**
     * A new list under the last link.
     */
    public function open(): self
    {
        $branch = new self();
        $this->nested[count($this->links) - 1][] = $branch;

        return $branch;
    }

    public function node(bool $ordered): ListNode
    {
        $items = [];
        foreach ($this->links as $at => $link) {
            $children = [new Paragraph([$link])];
            foreach ($this->nested[$at] ?? [] as $branch) {
                $children[] = $branch->node($ordered);
            }
            $items[] = new ListItem($children);
        }
        $marker = $ordered ? new ListNodeMarkerOrdered('ordered', OrderedStyle::Decimal, OrderedDelimiter::Period)
            : new ListNodeMarkerBullet('bullet', BulletChar::Hyphen);

        return new ListNode($items, $marker, ListSpacing::Tight);
    }
}
