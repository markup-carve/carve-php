<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Generator;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Writer\NodeRead;

/**
 * C2-B-133: the texts whose `%%` opens a line comment because the blank in front of it stands in another node, such as
 * the space of a lost break (C2-W-067). Mirrors carve-js `write-comment-openers.ts`.
 *
 * @internal
 */
final class CommentOpeners
{
    /**
     * @var int
     */
    private const OTHER = 0;

    /**
     * @var int
     */
    private const BLANK = 1;

    /**
     * Behind a line comment, up to the next hard break, nothing is text.
     *
     * @var int
     */
    private const COMMENT = 2;

    /**
     * @var list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private array $lists = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * The ids of the texts below `$group` that start behind a blank of another node; none where no text of `$nodes`, all
     * the nodes below the group, starts with the opener.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return array<int, true>
     */
    public function behindBlanks(array $group, array $nodes): array
    {
        $found = [];
        $this->lists = $this->startsText($nodes) ? [$group] : [];
        while (($list = array_pop($this->lists)) !== null) {
            $before = self::OTHER;
            foreach ($this->writtenOrder($list) as $node) {
                if ($before === self::BLANK && $node?->kind === NodeType::Text) {
                    $found[spl_object_id($node)] = true;
                }
                $before = $this->behind($node, $before);
            }
        }

        return $found;
    }

    private function behind(?Node $node, int $before): int
    {
        if ($node?->kind === NodeType::HardBreak) {
            return self::OTHER;
        }
        if ($before === self::COMMENT || ($node?->kind === NodeType::Comment && $node->string('form') === 'line')) {
            return self::COMMENT;
        }
        if ($node?->kind === NodeType::NonBreakingSpace) {
            return self::BLANK;
        }
        if ($node?->kind !== NodeType::Text) {
            return self::OTHER;
        }
        $value = $node->value ?? '';
        if ($value === '') {
            return $before;
        }

        return in_array($value[strlen($value) - 1], [' ', "\t"], true) ? self::BLANK : self::OTHER;
    }

    /**
     * The nodes of `$list` in written order, with the content in place of each form that has no mark in front of it. The
     * lists behind a mark are kept for later. Null stands for the parenthesis behind the base of a ruby.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $list
     *
     * @return \Generator<\MarkupCarve\Carve\Writer\Check\Node|null>
     */
    private function writtenOrder(array $list): Generator
    {
        $pending = array_reverse($list);
        while ($pending !== []) {
            $node = array_pop($pending);
            $marked = $node === null ? [] : $this->contentLists($node);
            $unmarked = $node !== null && $this->isUnmarked($node) ? array_shift($marked) : null;
            array_push($this->lists, ...$marked);
            if ($unmarked === null) {
                yield $node;

                continue;
            }
            if ($node?->kind === NodeType::Ruby) {
                $pending[] = null;
            }
            array_push($pending, ...array_reverse($unmarked));
        }
    }

    /**
     * The lists below `$node`; the content of a fallback comes first.
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private function contentLists(Node $node): array
    {
        if ($node->kind === NodeType::Ruby) {
            return $node->writtenLists();
        }
        $slots = $node->slotLists();
        if (isset($slots['fallback'])) {
            $slots = ['fallback' => $slots['fallback']] + $slots;
        }

        return array_values($slots);
    }

    private function isUnmarked(Node $node): bool
    {
        if ($node->kind === NodeType::SmallCaps || $node->kind === NodeType::Ruby) {
            return true;
        }
        $extension = $node->kind === NodeType::InlineExtension ? $node->readonly() : null;

        return $extension instanceof InlineExtension && !$this->read->spellsExtension($extension);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function startsText(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text && str_starts_with($node->value ?? '', Shape::LINE_COMMENT)) {
                return true;
            }
        }

        return false;
    }
}
