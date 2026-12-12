<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Pairs nodes with source tokens where foster parenting breaks the order the two share. The input is parsed once more
 * with every start tag and comment carrying its source offset, so the HTML parser moves the mark with the node.
 *
 * @internal
 */
final class SourceMarks
{
    /**
     * Written directly after the tag name: of two attributes with one name the tokenizer keeps the first.
     *
     * @var string
     */
    private const ATTRIBUTE = 'carve-source-offset';

    /**
     * The parser creates these once, and a later start tag only adds attributes to them, the mark included.
     *
     * @var array<string, true>
     */
    private const POSITIONAL = ['#doctype' => true, 'html' => true, 'head' => true, 'body' => true];

    /**
     * Token number within its tag, by source offset.
     *
     * @var array<int, int>
     */
    private array $numbers = [];

    /**
     * Source offset by node object id.
     *
     * @var array<int, int>
     */
    private array $offsets = [];

    /**
     * Offsets a node already has. A clone the parser makes of a formatting element repeats the mark of its original.
     *
     * @var array<int, true>
     */
    private array $claimed = [];

    private function __construct()
    {
    }

    /**
     * @param string $html
     * @param \MarkupCarve\Carve\Import\HtmlNode $root
     * @param array<string, array<int, int>> $tokens
     *
     * @return self|null Null when the marks changed the tree: the parser drops the fourth of four equal formatting elements, and
     *     marked ones are never equal.
     */
    public static function read(string $html, HtmlNode $root, array $tokens): ?self
    {
        if (!HtmlParser::html5()) {
            return null;
        }
        $marks = new self();
        $marked = HtmlParser::parse(str_replace("\0", "\u{FFFD}", $marks->mark($html, $tokens)));

        return $marks->pair($root, $marked) ? $marks : null;
    }

    public function covers(string $tag): bool
    {
        return !isset(self::POSITIONAL[$tag]);
    }

    /**
     * The number of the node's token within its tag, or null for an implied node or a clone. Ask in document order: the
     * original comes before its clones.
     */
    public function claim(HtmlNode $node): ?int
    {
        $offset = $this->offsets[spl_object_id($node)] ?? null;
        if ($offset === null || isset($this->claimed[$offset])) {
            return null;
        }
        $this->claimed[$offset] = true;

        return $this->numbers[$offset] ?? null;
    }

    /**
     * The token number behind a clone, the one its original claimed.
     */
    public function origin(HtmlNode $node): ?int
    {
        $offset = $this->offsets[spl_object_id($node)] ?? null;

        return $offset === null ? null : $this->numbers[$offset] ?? null;
    }

    /**
     * @param string $html
     * @param array<string, array<int, int>> $tokens
     */
    private function mark(string $html, array $tokens): string
    {
        $ends = [];
        foreach ($tokens as $tag => $positions) {
            if (isset(self::POSITIONAL[$tag])) {
                continue;
            }
            foreach (array_chunk($positions, 4) as $number => [$start, $end]) {
                $this->numbers[$start] = $number;
                $ends[$start] = $end;
            }
        }
        ksort($ends);
        $marked = '';
        $from = 0;
        foreach ($ends as $start => $end) {
            $marked .= substr($html, $from, $start - $from);
            if ($html[$start + 1] === '!' || $html[$start + 1] === '?' || $html[$start + 1] === '/') {
                $marked .= '<!--' . $start . '-->';
                $from = $end;

                continue;
            }
            $from = $start + strcspn($html, " \t\n\f\r/>", $start);
            $marked .= substr($html, $start, $from - $start) . ' ' . self::ATTRIBUTE . '="' . $start . '"';
        }

        return $marked . substr($html, $from);
    }

    /**
     * Whether the two trees have one shape; the offsets are read on the way.
     */
    private function pair(HtmlNode $root, HtmlNode $marked): bool
    {
        $pending = [[[$root], [$marked]]];
        while ($pending !== []) {
            [$nodes, $copies] = array_pop($pending);
            if (count($nodes) !== count($copies)) {
                return false;
            }
            $below = [];
            foreach ($nodes as $index => $node) {
                $copy = $copies[$index];
                if (!self::alike($node, $copy)) {
                    return false;
                }
                $mark = $copy->isComment() ? $copy->name : $copy->attr(self::ATTRIBUTE);
                if ($mark !== null) {
                    $this->offsets[spl_object_id($node)] = (int)$mark;
                }
                $below[] = [$node->children, $copy->children];
                $below[] = [$node->content ?? [], $copy->content ?? []];
            }
            array_push($pending, ...$below);
        }

        return true;
    }

    private static function alike(HtmlNode $node, HtmlNode $copy): bool
    {
        return $node->kind === $copy->kind && $node->foreign === $copy->foreign
            && ($node->isComment() || $node->name === $copy->name);
    }
}
