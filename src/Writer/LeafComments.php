<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Inline\Chars;
use function count;
use function strlen;

/**
 * Where the comments of a leaf open and close, in the order of its source. The leaf is read once, so that many openers
 * cost no more than a search each.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class LeafComments
{
    /**
     * @var int
     */
    private const OPENER = 0;

    /**
     * @var int
     */
    private const CLOSER = 1;

    /**
     * @var int
     */
    private const LINE_COMMENT = 2;

    /**
     * @var int
     */
    private const LINE_END = 3;

    /**
     * @var int
     */
    private const BLANK_LINE = 4;

    /**
     * @var int The start of any node but a text, a break and a line comment.
     */
    private const START = 5;

    /**
     * @var int A closer in a line comment with more of the comment behind it.
     */
    private const EXPOSER = 6;

    /**
     * The places in a value. The `{%}` holds an opener and a closer. A line end in front of another one, with blanks between
     * them, is a blank line; a carriage return alone is content (C2-B-010).
     *
     * @var string
     */
    private const PLACES = '/\{(?=%)|%\}|\r?\n(?<blank>(?=[ \t\r]*+\n))?/';

    /**
     * @var array<int, array<int>> The places by kind, ascending.
     */
    private array $places = [[], [], [], [], [], [], []];

    /**
     * @var array<int, array<int>> The characters of the content in front of each place, and one for each node.
     */
    private array $counts = [[], [], [], [], [], [], []];

    /**
     * @var array<string, int> The place at the start of each text, by path.
     */
    private array $texts = [];

    /**
     * @var array<int, true> The starts of the nodes whose closer a line comment in them takes, by index. They are lost and
     *   reported with either spelling.
     */
    private array $broken = [];

    private int $place = 0;

    private int $count = 0;

    private readonly SourceFields $fields;

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path The path of the list.
     */
    public function __construct(array $nodes, string $path)
    {
        $this->fields = new SourceFields();
        $this->addNodes($nodes, $path);
        $this->places[self::START] = array_values(array_diff_key($this->places[self::START], $this->broken));
    }

    /**
     * C2-I-043, C2-I-050: whether the `{%` at `$i` of the text opens a comment that ends in the leaf. Its body is raw, so
     * it runs over the closer of a mark, but not over a blank line. `$value` starts at the offset `$cut` of the text.
     */
    public function closes(string $value, int $i, string $path, int $cut): bool
    {
        $text = $this->texts[$path] ?? null;
        if ($text === null || ($i + 2 < strlen($value) && Chars::isGlue(Chars::at($value, $i + 2)))) {
            return false;
        }
        $opener = $text + $cut + $i;
        $closer = $this->next(self::CLOSER, $opener + 2);

        return $closer !== null
            && $this->places[self::CLOSER][$closer] < $this->placeOf(self::BLANK_LINE, $this->next(self::BLANK_LINE, $opener));
    }

    /**
     * C2-W-117: whether the `{%` at `$i` of the text keeps more characters without a backslash. A line comment inside a mark
     * takes the rest of its line. A comment that opens in front of it takes the line comment, and gives back the text behind
     * its own closer.
     */
    public function isBareNearer(int $i, string $path): bool
    {
        $text = $this->texts[$path] ?? null;
        if ($text === null) {
            return false;
        }
        $from = $text + $i + 2;
        $comment = $this->next(self::LINE_COMMENT, $from);
        $closer = $this->next(self::CLOSER, $from);
        $opener = $this->next(self::OPENER, $text + $i);
        if ($opener === null || $comment === null || $closer === null) {
            return false;
        }
        $start = $this->places[self::LINE_COMMENT][$comment];
        $end = $this->places[self::CLOSER][$closer];
        // Of more openers, the last one takes the fewest characters.
        if ($end < $start || $this->placeOf(self::OPENER, $this->next(self::OPENER, $from)) < $start) {
            return false;
        }
        // The rest of a line comment behind its closer would become text.
        if ($this->placeOf(self::EXPOSER, $this->next(self::EXPOSER, $end)) === $end) {
            return false;
        }
        $lineEnd = $this->next(self::LINE_END, $start);
        if ($this->placeOf(self::LINE_END, $lineEnd) < $end) {
            return false;
        }
        $behind = min(
            $this->countOf(self::LINE_END, $lineEnd),
            $this->countOf(self::LINE_COMMENT, $this->next(self::LINE_COMMENT, $end)),
        ) - $this->counts[self::CLOSER][$closer];

        return $behind >= $this->counts[self::LINE_COMMENT][$comment] - $this->counts[self::OPENER][$opener];
    }

    /**
     * Whether the comment that the `{%` at `$i` of the text opens takes a node that a backslash keeps. The node would be
     * lost with it unreported, and a code span would lose its first backtick and end in another line.
     */
    public function takesNode(int $i, string $path): bool
    {
        $from = ($this->texts[$path] ?? 0) + $i + 2;

        return $this->placeOf(self::START, $this->next(self::START, $from))
        < $this->placeOf(self::CLOSER, $this->next(self::CLOSER, $from));
    }

    /**
     * The index of the first place of a kind at or behind `$from`.
     */
    private function next(int $kind, int $from): ?int
    {
        $places = $this->places[$kind];
        $low = 0;
        $high = count($places);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($places[$mid] < $from) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return isset($places[$low]) ? $low : null;
    }

    private function placeOf(int $kind, ?int $index): int
    {
        return $index === null ? PHP_INT_MAX : $this->places[$kind][$index];
    }

    private function countOf(int $kind, ?int $index): int
    {
        return $index === null ? $this->count : $this->counts[$kind][$index];
    }

    private function add(int $kind, int $offset = 0, int $counted = 0): void
    {
        $this->places[$kind][] = $this->place + $offset;
        $this->counts[$kind][] = $this->count + $counted;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     */
    private function addNodes(array $nodes, string $path): void
    {
        foreach ($nodes as $k => $node) {
            $this->addNode($node, $path . '/' . $k);
        }
    }

    private function addNode(Node $node, string $path): void
    {
        if ($node instanceof Text) {
            $this->texts[$path] = $this->place;
            $this->addValue($node->value, true);
        } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
            $this->add(self::LINE_END);
        } elseif ($node instanceof Comment) {
            $this->addComment($node);
        } else {
            $start = count($this->places[self::START]);
            $this->add(self::START);
            $from = $this->place++;
            $this->count++;
            $this->addFields($this->fields->of($node), $path);
            if ($this->endsInLineComment($from)) {
                $this->broken[$start] = true;
            }
        }
        $this->addValue(BraceBlock::of($node), false);
        $this->place++;
    }

    private function endsInLineComment(int $from): bool
    {
        $comments = $this->places[self::LINE_COMMENT];
        $comment = $comments[count($comments) - 1] ?? -1;
        $ends = $this->places[self::LINE_END];

        return $comment > $from && ($ends[count($ends) - 1] ?? -1) < $comment;
    }

    private function addComment(Comment $node): void
    {
        $braced = $node->form === CommentForm::Braced;
        $this->add($braced ? self::START : self::LINE_COMMENT);
        $this->place++;
        if ($braced) {
            $this->addValue($node->value, false);
            $this->add(self::CLOSER);

            return;
        }
        // Outside of a cell a line comment writes its line feeds as spaces, and in a cell it has none.
        $value = str_replace("\n", ' ', rtrim($node->value, " \t"));
        $closer = Marks::COMMENT . Marks::RBRACE;
        $end = strlen($value) - 2;
        for ($at = strpos($value, $closer); $at !== false && $at < $end; $at = strpos($value, $closer, $at + 2)) {
            $this->add(self::EXPOSER, $at);
        }
        $this->addValue($value, false);
    }

    /**
     * @param array<DecodedValue> $fields
     * @param string $path
     */
    private function addFields(array $fields, string $path): void
    {
        foreach ($fields as $name => $value) {
            if ($value instanceof Node) {
                $this->addNode($value, $path . '/' . $name);
            } elseif (is_array($value)) {
                $this->addFields($value, $path . '/' . $name);
            } elseif (is_string($value)) {
                $this->addValue($value, $name === 'value' || $name === 'alt');
            }
        }
    }

    private function addValue(string $value, bool $counted): void
    {
        preg_match_all(self::PLACES, $value, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $characters = 0;
        $from = 0;
        foreach ($found as $match) {
            [$spelled, $at] = $match[0];
            if ($counted) {
                $characters += mb_strlen(substr($value, $from, $at - $from), 'UTF-8');
                $from = $at;
            }
            $kind = match ($spelled) {
                Marks::LBRACE => self::OPENER,
                Marks::COMMENT . Marks::RBRACE => self::CLOSER,
                default => self::LINE_END,
            };
            // A closer counts as read, a line end does not.
            $this->add($kind, $at, $counted ? $characters + ($kind === self::CLOSER ? 2 : 0) : 0);
            if (isset($match['blank'])) {
                $this->add(self::BLANK_LINE, $at, $characters);
            }
        }
        $this->place += strlen($value);
        $this->count += $counted ? $characters + mb_strlen(substr($value, $from), 'UTF-8') : 0;
    }
}
