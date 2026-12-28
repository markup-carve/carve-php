<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088: compares the lines of blocks that a node over a blank line splits with the blocks of the parse that hold them.
 * It only asks for escapes and forms, as that node has the report (carve-js `comparePlaced`, write-check-placed.ts).
 *
 * @internal
 */
final class PlacedComparison
{
    /**
     * @var list<array{list<\MarkupCarve\Carve\Writer\Check\Node>, int, int}>
     */
    private array $lines = [];

    private int $next = 0;

    /**
     * The nodes that only the parse has. They are held, so no id is given twice.
     *
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    private array $standIns = [];

    public function __construct(private readonly Check $c)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param int $formsBefore The number of forms asked for before the comparison of `$es`.
     */
    public function compare(array $es, array $as, int $formsBefore): void
    {
        $c = $this->c;
        $source = $c->source;
        $from = ($as[0] ?? null)?->start;
        $to = $as === [] ? null : $as[count($as) - 1]->end;
        if ($source === null || $from === null || $to === null) {
            return;
        }
        $lineEnd = strpos($source, "\n", min($to, strlen($source)));
        $forms = [];
        foreach (array_slice($c->forms, $formsBefore) as $node) {
            $forms[spl_object_id($node)] = true;
        }
        foreach ((new PlacedLines($c->w))->find($es, $source, $from, $lineEnd === false ? strlen($source) : $lineEnd + 1) as $line) {
            if (!$this->isRepaired($line[0], $forms)) {
                $this->lines[] = $line;
            }
        }
        $losses = $c->losses;
        $misaligned = $c->misaligned;
        $escapeCount = count($c->escapes);
        $formCount = count($c->forms);
        $this->leaves($as);
        $c->losses = $losses;
        $c->misaligned = $misaligned;
        $this->dropStandIns($escapeCount, $formCount);
    }

    /**
     * Whether this round already asked for an escape or a form in `$nodes`: a second repair of one opener takes another
     * character.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param array<int, true> $forms
     */
    private function isRepaired(array $nodes, array $forms): bool
    {
        while (($node = array_pop($nodes)) !== null) {
            $id = spl_object_id($node);
            if (isset($forms[$id]) || ($node->kind === NodeType::Text && isset($this->c->marks[$id]))) {
                return true;
            }
            array_push($nodes, ...$node->children());
        }

        return false;
    }

    private function dropStandIns(int $escapeCount, int $formCount): void
    {
        $c = $this->c;
        $isOwn = fn (Node $node): bool => !isset($this->standIns[spl_object_id($node)]);
        foreach ($c->takeEscapes($escapeCount) as $escape) {
            if ($isOwn($escape->node)) {
                $c->escapes[] = $escape;
            } else {
                unset($c->constructs[spl_object_id($escape)], $c->closers[spl_object_id($escape)]);
            }
        }
        array_push($c->forms, ...array_filter(array_splice($c->forms, $formCount), $isOwn));
    }

    /**
     * Compares each block of the parse without blocks of its own, and each title, in the order of the source.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $blocks
     */
    private function leaves(array $blocks): void
    {
        $pending = array_reverse($blocks);
        while (($node = array_pop($pending)) !== null) {
            $title = $node->slot('title') ?? [];
            if ($title !== []) {
                $this->leaf($title, $title[0]->start, $title[count($title) - 1]->end);
            }
            $content = Compare::isInlineParent($node) ? $node->children() : [];
            $below = $content === [] ? $node->children() : [];
            if ($below !== []) {
                array_push($pending, ...array_reverse($below));
            } else {
                $this->leaf($content, $node->start, $node->end);
            }
            $caption = ($node->slot('caption') ?? [])[0] ?? null;
            if ($caption !== null) {
                $pending[] = $caption;
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $content
     * @param int|null $start
     * @param int|null $end
     */
    private function leaf(array $content, ?int $start, ?int $end): void
    {
        if ($start === null || $end === null) {
            return;
        }
        $this->openers($start, ($content[0] ?? null)?->start);
        $from = $this->next;
        while (($this->lines[$this->next][1] ?? PHP_INT_MAX) < $end) {
            $this->next++;
        }
        if ($from === $this->next || $content === []) {
            return;
        }
        $children = $this->expected($content, array_slice($this->lines, $from, $this->next - $from));
        $this->c->compare()->compareBlock(
            $this->standIn(Node::of(NodeType::Paragraph, $children)),
            Node::of(NodeType::Paragraph, $content),
        );
    }

    /**
     * C2-W-092: the lines whose start is the marker of the block of the parse at `$leaf`, whose content starts at
     * `$content`.
     */
    private function openers(int $leaf, ?int $content): void
    {
        for (; isset($this->lines[$this->next]); $this->next++) {
            [$nodes, $start, $end] = $this->lines[$this->next];
            $isOpener = $start < $leaf || ($content === null ? $start === $leaf : $start < $content && $end > $content);
            if (!$isOpener) {
                return;
            }
            $this->c->compare()->escapeLineStart($nodes, 0, $nodes[0]);
        }
    }

    /**
     * The children `$parsed` of a leaf with the nodes of `$lines` in the place of what these were read as.
     *
     * @param non-empty-list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param list<array{list<\MarkupCarve\Carve\Writer\Check\Node>, int, int}> $lines
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function expected(array $parsed, array $lines): array
    {
        $nodes = [];
        $at = 0;
        $end = 0;
        // An attribute line of the tree that the parse took for the paragraph below it.
        for ($first = $parsed[0]->start ?? 0; isset($lines[$at]) && $lines[$at][1] < $first; $at++) {
            array_push($nodes, ...$lines[$at][0]);
            $nodes[] = $this->standIn(Node::of(NodeType::SoftBreak, []));
        }
        foreach ($parsed as $child) {
            if ($child->start === null || $child->end === null) {
                continue;
            }
            $end = max($end, $child->start);
            for (; isset($lines[$at]) && $lines[$at][1] < $child->end; $at++) {
                if ($lines[$at][1] > $end) {
                    $nodes[] = $this->sourceText($end, $lines[$at][1]);
                }
                array_push($nodes, ...$lines[$at][0]);
                $end = $lines[$at][2];
            }
            if ($end === $child->start) {
                $nodes[] = $this->standIn($child);
            } elseif ($end < $child->end) {
                $nodes[] = $this->sourceText($end, $child->end);
            }
            $end = max($end, $child->end);
        }

        return $nodes;
    }

    private function sourceText(int $from, int $to): Node
    {
        return $this->standIn(Node::text(substr($this->c->source ?? '', $from, $to - $from)));
    }

    private function standIn(Node $node): Node
    {
        $this->standIns[spl_object_id($node)] = $node;

        return $node;
    }
}
