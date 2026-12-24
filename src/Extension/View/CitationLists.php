<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\OrderedDelimiter;
use MarkupCarve\Carve\Ast\Enum\OrderedStyle;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use function array_slice;
use function count;
use function spl_object_id;

/**
 * The generated list of cited entries (C2-X-058): numbered, or under author-date a bullet list sorted by author; each
 * item carries the entry's id and back-links to its uses.
 *
 * @internal
 */
final readonly class CitationLists
{
    /**
     * @param string $mode
     * @param array<string, \MarkupCarve\Carve\Extension\View\CitationEntry> $entries
     * @param \MarkupCarve\Carve\Extension\View\CitationNumbers $numbers
     * @param \MarkupCarve\Carve\Extension\View\ViewApparatus $apparatus
     */
    public function __construct(
        private string $mode,
        private array $entries,
        public CitationNumbers $numbers,
        private ViewApparatus $apparatus,
    ) {
    }

    /**
     * The list a directive places: its keys in source order, numbered from the first.
     *
     * @param list<string> $keys
     */
    public function sourceList(array $keys): ListNode
    {
        return $this->list($keys, $this->numbers->numbers[$keys[0] ?? ''] ?? 1);
    }

    /**
     * The list at the end of a document without a directive: the cited keys, by author under author-date.
     *
     * @param list<string> $keys
     */
    public function citedList(array $keys): ListNode
    {
        if ($this->mode === CitationEntry::AUTHOR_DATE) {
            // Code point order, so every host sorts alike.
            usort($keys, fn (string $a, string $b): int => strcmp(
                $this->entries[$a]->author ?? $a,
                $this->entries[$b]->author ?? $b,
            ));
        }

        return $this->list($keys, 1);
    }

    /**
     * @param list<string> $keys
     * @param int $start
     */
    private function list(array $keys, int $start): ListNode
    {
        $items = [];
        $written = [];
        foreach ($keys as $key) {
            $source = ($this->entries[$key] ?? null)->blocks ?? [];
            $blocks = $this->apparatus->coreBlocks($source);
            // Terms that share a description each write it, and its ids stay on the first one.
            $first = $source === [] ? null : spl_object_id($source[0]);
            if ($first !== null && isset($written[$first])) {
                $blocks = $this->apparatus->withoutIds($blocks, BlockContent::class);
            } elseif ($first !== null) {
                $written[$first] = true;
            }
            $items[] = $this->item($blocks, $this->numbers->refIds[$key] ?? $key, $this->numbers->useIds[$key] ?? []);
        }
        $marker = $this->mode === CitationEntry::AUTHOR_DATE
            ? new ListNodeMarkerBullet(BulletChar::Hyphen)
            : new ListNodeMarkerOrdered(OrderedStyle::Decimal, OrderedDelimiter::Period, $start === 1 ? null : $start);

        return new ListNode($items, $marker, ListSpacing::Tight, new Attributes(classes: ['references']));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     * @param string $id
     * @param list<string> $uses
     */
    private function item(array $blocks, string $id, array $uses): ListItem
    {
        $links = [];
        foreach ($uses as $use) {
            array_push($links, new Text(' '), new Link([new Text('↩')], '#' . $use, attrs: new Attributes(classes: ['ref-backref'])));
        }
        $tail = array_slice($links, 1);
        if (count($blocks) === 1 && $blocks[0] instanceof Paragraph) {
            $children = [new Paragraph([...$blocks[0]->children, ...$links])];
        } elseif ($blocks === []) {
            $children = $links === [] ? [] : [new Paragraph($tail)];
        } else {
            $children = $links === [] ? $blocks : [...$blocks, new Paragraph($tail)];
        }

        return new ListItem($children, attrs: new Attributes($id));
    }
}
