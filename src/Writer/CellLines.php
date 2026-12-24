<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-L-035, C2-W-067: the content of a pipe table cell on its rows. A hard break is spelled with a continuation row; any
 * other break is written as a space.
 *
 * @internal
 */
final readonly class CellLines
{
    public function __construct(private NodeRead $read, private State $w)
    {
    }

    /**
     * The fragments of a cell by continuation line and covered column.
     *
     * @param string $content The content with a line feed at each break and each recorded wrap.
     * @param array<array{0: int, 1: int}> $places The continuation line and the covered column of each recorded wrap.
     * @param \MarkupCarve\Carve\Ast\Node|null $block
     *
     * @return array<int, array<int, string>>
     */
    public function fragments(string $content, array $places, ?Node $block): array
    {
        $nodes = $this->read->childList($block);
        $parts = explode("\n", $this->withoutFinalBreak($content, $nodes));
        if ($places === [] || count($places) !== count($parts) - 1) {
            return array_chunk($this->keepsRows($parts, $places, $nodes) ? $parts : $this->broken($parts), 1);
        }
        // C2-B-184: the fragments join column by column, so the content holds them by covered column, then line.
        usort($places, static fn (array $x, array $y): int => [$x[1], $x[0]] <=> [$y[1], $y[0]]);
        $fragments = [0 => [$parts[0]]];
        foreach ($places as $at => [$line, $col]) {
            $fragments[$line][$col] = $parts[$at + 1];
        }

        return $fragments;
    }

    /**
     * Whether an edit only added hard breaks to a cell whose recorded rows end its line comments (C2-W-059).
     *
     * @param list<string> $parts
     * @param array<array{0: int, 1: int}> $places
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function keepsRows(array $parts, array $places, array $nodes): bool
    {
        $joins = array_filter(array_slice($parts, 0, -1), static fn (string $part): bool => !self::endsInBreak($part));
        if (count($joins) !== count($places) || array_filter(array_column($places, 1)) !== []) {
            return false;
        }
        foreach ($nodes as $node) {
            if ($node instanceof Comment && $this->isLineComment($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-102: a hard break ends the line of its fragment, so the wrap behind it adds none, and one that ends the cell is
     * its backslash before the closing pad.
     *
     * @param string $content
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function withoutFinalBreak(string $content, array $nodes): string
    {
        if (end($nodes) instanceof HardBreak && str_ends_with($content, "\\\n")) {
            // A cell of only a hard break has no first line to break from.
            $content = count($nodes) === 1 ? '\\ ' : substr($content, 0, -1) . ' ';
        }

        return (string)preg_replace('/(?<!\\\\)((?:\\\\\\\\)*\\\\\n)\n/', '$1', $content);
    }

    /**
     * C2-L-035: `$parts` with a space between two of them, but a new line behind a part that ends in a hard break.
     *
     * @param list<string> $parts
     *
     * @return list<string>
     */
    private function broken(array $parts): array
    {
        $lines = [];
        $line = [];
        $last = count($parts) - 1;
        foreach ($parts as $at => $part) {
            $line[] = $part;
            if ($at < $last && !self::endsInBreak($part)) {
                continue;
            }
            // The blanks that start a fragment are padding of the cell; the text that holds them is reported.
            $joined = implode(' ', $line);
            $lines[] = $lines === [] ? $joined : ltrim($joined, " \t");
            $line = [];
        }
        // Without content behind it the break ends the cell.
        if (count($lines) > 1 && end($lines) === '') {
            array_pop($lines);
            $lines[] = array_pop($lines) . ' ';
        }

        return $lines;
    }

    /**
     * C2-I-102: whether the text ends in a backslash that no other one escapes.
     */
    public static function endsInBreak(string $text): bool
    {
        return (strlen($text) - strlen(rtrim($text, '\\'))) % 2 === 1;
    }

    /**
     * Reports what does not read back at a line end of the cell: a text with a line feed, a soft break, a hard break inside
     * a form that no row crosses, and what a line comment takes.
     *
     * @param \MarkupCarve\Carve\Ast\Node $block
     * @param string $path The path of `$block`.
     */
    public function lose(Node $block, string $path): void
    {
        $nodes = $this->read->childList($block);
        $losses = new CellLosses($this->read, $this->w->lostAt(...));
        $losses->find($nodes, $path . '/children', false);
        foreach ($losses->texts as $at) {
            $this->w->lose($at, 'text', 'value');
        }
        foreach ($losses->breaks as $at => $kind) {
            $this->w->lose($at, $kind, null);
        }
        $this->loseCommented($nodes, $path . '/children', $losses->hasSoftBreak);
    }

    /**
     * C2-W-059: a line comment takes the rest of its row. The hard break that ends the row is reported, and with `$joined`,
     * a soft break written as a space, each text between the two at its own value.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $joined
     */
    private function loseCommented(array $nodes, string $path, bool $joined): void
    {
        $commented = false;
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            if (isset($this->w->wrapStarts[$here]) || ($node instanceof Text && isset($this->w->wrapPoints[$here]))) {
                $commented = false;
            }
            if ($node instanceof Comment) {
                $commented = $commented || $this->isLineComment($node);
            } elseif ($commented && $node instanceof HardBreak) {
                $this->w->lose($here, Kinds::name($node), null);
                // A backslash that ends the comment pairs with the one of the break, which then ends no row.
                $before = $nodes[$at - 1] ?? null;
                $commented = $before instanceof Comment && $this->isLineComment($before) && self::endsInBreak($before->value);
                $joined = $joined || $commented;
            } elseif ($commented && $joined && $node instanceof Text && $node->value !== '') {
                $this->w->lose($here, 'text', 'value');
            }
        }
    }

    private function isLineComment(Comment $node): bool
    {
        return $this->read->form($node) !== 'braced';
    }
}
