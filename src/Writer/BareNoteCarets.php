<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Node as TreeNode;

/**
 * C2-I-089, C2-W-088, C2-W-125 case five: behind a text `^[` a `[^` is an ordinary bracket, so the backslashes there go
 * where the leaf block still reads back. Each leaf tries all of them, then its carets, then the longest run of its
 * first carets. One parse of the whole source decides a trial of every leaf.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class BareNoteCarets
{
    /**
     * @var int The parses of one write at most (C2-W-133).
     */
    private const MAX_ROUNDS = 16;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\NoteCaretLeaf>
     */
    private array $leaves = [];

    /**
     * The leaf blocks of the source.
     */
    private int $count = 0;

    /**
     * @param \MarkupCarve\Carve\Writer\CompareSession $compare
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, DecodedValue> $options
     */
    public function __construct(
        private readonly CompareSession $compare,
        private readonly NodeRead $read,
        private readonly array $options,
    ) {
    }

    public function in(string $source): string
    {
        if (!$this->mayHold($source)) {
            return $source;
        }
        $tree = $this->compare->read($source, $this->options);
        $prints = $this->collect($source, $tree);
        for ($round = 0; $round < self::MAX_ROUNDS && $this->isOpen(); $round++) {
            $read = $this->leafBlocks($this->compare->unpositioned($this->trial($source), $this->options));
            foreach ($this->leaves as $index => $leaf) {
                if ($leaf->isOpen()) {
                    $leaf->decide(count($read) === $this->count && $this->fingerprint($read[$index]) === $prints[$index]);
                }
            }
        }
        $this->settle();
        $bare = $this->trial($source);

        // A leaf may define what another one refers to.
        return $bare !== $source
            && $this->compare->print($this->compare->unpositioned($bare, $this->options)) === $this->compare->print($tree)
            ? $bare : $source;
    }

    /**
     * Whether an escaped bracket or caret and a caret pair stand behind a note opener.
     */
    private function mayHold(string $source): bool
    {
        return preg_match('/\^\\\\?\[/', $source, $note, PREG_OFFSET_CAPTURE) === 1
            && preg_match('/\[\\\\?\^/', $source, $pair, 0, $note[0][1] + 1) === 1
            && preg_match('/\\\\[\^\[\]]/', $source, $escape, 0, $note[0][1]) === 1;
    }

    private function isOpen(): bool
    {
        foreach ($this->leaves as $leaf) {
            if ($leaf->isOpen()) {
                return true;
            }
        }

        return false;
    }

    private function settle(): void
    {
        foreach ($this->leaves as $leaf) {
            $leaf->settle();
        }
    }

    /**
     * The source without the backslashes each leaf tries to leave out.
     */
    private function trial(string $source): string
    {
        $out = '';
        $from = 0;
        foreach ($this->leaves as $leaf) {
            foreach ($leaf->dropped() as $at) {
                $out .= substr($source, $from, $at - $from);
                $from = $at + 1;
            }
        }

        return $out . substr($source, $from);
    }

    /**
     * Remembers the leaves with a backslash to decide.
     *
     * @return array<int, string> The print of each of them.
     */
    private function collect(string $source, Document $tree): array
    {
        $prints = [];
        $end = 0;
        $leaves = $this->leafBlocks($tree);
        $this->count = count($leaves);
        foreach ($leaves as $index => $leaf) {
            [$start, $stop] = $this->read->offsets($leaf) ?? [0, 0];
            $found = $start < $end ? null
                : (new NoteCaretScan($source, $start, $stop, $this->skipped($leaf)))->leaf($this->holdsPair($leaf));
            if ($found !== null) {
                $this->leaves[$index] = $found;
                $prints[$index] = $this->fingerprint($leaf);
                $end = $stop;
            }
        }

        return $prints;
    }

    private function fingerprint(Node $leaf): string
    {
        return TreeEquality::fingerprint($this->compare->form($leaf));
    }

    private function holdsPair(Node $node): bool
    {
        foreach ($this->read->childList($node) as $child) {
            $first = $child instanceof Link || $child instanceof Span ? $child->children[0] ?? null : null;
            if (
                ($first instanceof Text && str_starts_with($first->value, '^'))
                || ($child instanceof Image && str_contains($child->alt ?? '', '[^'))
                || $this->holdsPair($child)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{int, int}> The ranges without an escape to decide: nodes that are not text, such as an image,
     *   whose alt text C2-W-097 spells, references, which keep their raw text (C2-W-075), and what stands behind the
     *   text of a link or a span.
     */
    private function skipped(Node $node): array
    {
        $ranges = [];
        foreach ($this->read->childList($node) as $child) {
            $range = $this->read->offsets($child);
            if ($range === null || $child instanceof Text) {
                continue;
            }
            $children = $this->read->childList($child);
            if ($child instanceof InlineFootnote || $children === [] || $this->read->has($child, 'refForm')) {
                $ranges[] = $range;

                continue;
            }
            array_push($ranges, ...$this->skipped($child));
            $end = $child instanceof Link || $child instanceof Span ? $this->read->offsets($children[count($children) - 1]) : null;
            if ($end !== null && $end[1] + 1 < $range[1]) {
                $ranges[] = [$end[1] + 1, $range[1]];
            }
        }

        return $ranges;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function leafBlocks(Node $node): array
    {
        $leaves = [];
        $caption = $this->read->node($node, 'caption');
        foreach ([...$this->read->childList($node), ...($caption === null ? [] : [$caption])] as $child) {
            if ($child instanceof Table && ($this->options['alignTables'] ?? false) === true) {
                // The columns are padded for the escapes that stand.
                continue;
            }
            if (isset(TreeNode::INLINE_PARENTS[$this->read->kind($child)->value ?? ''])) {
                $leaves[] = $child;
            } else {
                array_push($leaves, ...$this->leafBlocks($child));
            }
        }

        return $leaves;
    }
}
