<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * The nodes that the bare text of a written leaf block opens on a bracket (`[`, `^[`, `![`) and the block does not hold
 * there: the reported openers of C2-W-088.
 *
 * @internal
 */
final class BracketOpeners
{
    private string $bare;

    /**
     * @var array<int> The offsets in the source of the backslashes that `$bare` leaves out, ascending.
     */
    private array $escapes = [];

    public function __construct(private NodeRead $nodeRead, private string $source)
    {
        $this->bare = '';
        $from = 0;
        for ($at = strpos($source, Atom::ESCAPE); $at !== false; $at = strpos($source, Atom::ESCAPE, min($at + 2, strlen($source)))) {
            if (Text::isPunct($source[$at + 1] ?? '')) {
                $this->escapes[] = $at;
                $this->bare .= substr($source, $from, $at - $from);
                $from = $at + 1;
            }
        }
        $this->bare .= substr($source, $from);
    }

    /**
     * The source without its backslashes before ASCII punctuation.
     */
    public function bare(): string
    {
        return $this->bare;
    }

    /**
     * The backslashes of `$leaf` that a round placed before a caret at the end of link text, and whether the bare text
     * holds more nodes of one type that open on a bracket, which reports the kind for the whole leaf. Where it opens one
     * elsewhere instead, a bare bracket in the text shows that only the reported openers took a backslash.
     *
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     * @param \MarkupCarve\Carve\Ast\Node $bareLeaf
     *
     * @return array{array<int, true>, bool}
     */
    public function reported(Node $leaf, Node $bareLeaf): array
    {
        $held = [];
        $counts = [];
        $bracketLeft = false;
        foreach ($this->nodes($leaf) as $node) {
            [$start, $end] = $this->nodeRead->offsets($node) ?? [0, 0];
            if ($this->nodeRead->is($node, NodeType::Text)) {
                $bracketLeft = $bracketLeft || $this->hasBareBracket($start, $end);
            } else {
                $type = Kinds::name($node);
                $held[$type . ' ' . ($start - $this->escapesBefore($start))] = true;
                $counts[$type] = ($counts[$type] ?? 0) - 1;
            }
        }
        $opened = [];
        foreach ($this->nodes($bareLeaf) as $node) {
            $start = $this->nodeRead->offsets($node)[0] ?? -1;
            if ($this->nodeRead->is($node, NodeType::Text) || !$this->opensOnBracket($start)) {
                continue;
            }
            $type = Kinds::name($node);
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            if (!isset($held[$type . ' ' . $start])) {
                $opened[$start] = true;
            }
        }
        $escapes = [];
        foreach ($opened === [] ? [] : $this->labelEnds($leaf) as $at) {
            if (!$bracketLeft || isset($opened[$at - $this->escapesBefore($at)])) {
                $escapes[$at] = true;
            }
        }

        return [$escapes, max([0, ...array_values($counts)]) > 0];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     *
     * @return list<int> The backslashes before a bracket and a caret at the end of link text.
     */
    private function labelEnds(Node $leaf): array
    {
        [$start, $end] = $this->nodeRead->offsets($leaf) ?? [0, 0];
        $text = substr($this->source, $start, $end - $start);
        $found = [];
        for ($at = strpos($text, '\\[^]('); $at !== false; $at = strpos($text, '\\[^](', $at + 1)) {
            $found[] = $start + $at;
        }

        return $found;
    }

    private function hasBareBracket(int $start, int $end): bool
    {
        $text = (string)preg_replace('/\\\\./s', '', substr($this->source, $start, $end - $start));

        return str_contains($text, Atom::OPEN);
    }

    private function opensOnBracket(int $start): bool
    {
        $first = $this->bare[$start] ?? '';

        return $start >= 0 && ($first === Atom::OPEN
            || (in_array($first, ['!', Atom::CARET], true) && ($this->bare[$start + 1] ?? '') === Atom::OPEN));
    }

    private function escapesBefore(int $offset): int
    {
        $low = 0;
        $high = count($this->escapes);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->escapes[$middle] < $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(Node $root): array
    {
        $found = [];
        $pending = $this->nodeRead->childList($root);
        while ($pending !== []) {
            $node = array_pop($pending);
            $found[] = $node;
            array_push($pending, ...$this->nodeRead->childList($node));
        }

        return $found;
    }
}
