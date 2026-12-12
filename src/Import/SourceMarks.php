<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Pairs nodes with source tokens where a table breaks the order the two share. The input is parsed once more with start
 * tags and comments carrying their source offset, so the HTML parser moves the mark with the node.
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
     * The parser reopens at most three equal formatting elements. Marks would make equal elements differ and lift that
     * limit, so a formatting tag used more often stays unmarked and is paired by its order within its container.
     *
     * @var int
     */
    private const MAX_MARKED_FORMATTING = 3;

    /**
     * Start, content start, end and close of each marked token, by source offset. The parser may rename a node (`image`
     * becomes `img`), so nothing here goes by name.
     *
     * @var array<int, array{int, int, int, int}>
     */
    private array $tokens = [];

    /**
     * Unmarked formatting tokens by source offset.
     *
     * @var array<int, array{string, array{int, int, int, int}}>
     */
    private array $formatting = [];

    /**
     * The formatting tokens of each container, by container offset and tag.
     *
     * @var array<int, array<string, array{next: int, tokens: list<array{int, int, int, int}>}>>
     */
    private array $queues = [];

    /**
     * Source offset by node object id.
     *
     * @var array<int, int>
     */
    private array $offsets = [];

    /**
     * Names of the marked elements that can contain formatting, by source offset.
     *
     * @var array<int, string>
     */
    private array $elements = [];

    /**
     * Offset of the nearest marked element around an unmarked formatting node, by node object id.
     *
     * @var array<int, int>
     */
    private array $containers = [];

    /**
     * Offsets a node already has. A clone the parser makes of a formatting element repeats the mark of its original.
     *
     * @var array<int, true>
     */
    private array $claimed = [];

    /**
     * While containers are read: the end of each open element, the container of formatting in it, and whether that is
     * fostered.
     *
     * @var list<array{int, int, bool}>
     */
    private array $open = [];

    private function __construct()
    {
    }

    /**
     * @param string $html
     * @param \MarkupCarve\Carve\Import\HtmlNode $root
     * @param array<string, array<int, int>> $tokens
     *
     * @return self|null Null when the scan took text for a tag, so that the marks changed the tree.
     */
    public static function read(string $html, HtmlNode $root, array $tokens): ?self
    {
        if (!HtmlParser::html5()) {
            return null;
        }
        $marks = new self();
        $marks->index($tokens);
        if (!$marks->pair($root, HtmlParser::parse(str_replace("\0", "\u{FFFD}", $marks->mark($html))))) {
            return null;
        }
        $marks->queueFormatting();

        return $marks;
    }

    public function covers(string $tag): bool
    {
        return !isset(self::POSITIONAL[$tag]);
    }

    /**
     * Call in document order: the first node with a mark is the original, a later one its clone. An implied node has none.
     */
    public function assign(HtmlNode $node, SourceAnchorMatches $anchors): void
    {
        $offset = $this->offsets[spl_object_id($node)] ?? null;
        $origin = $offset === null ? null : $this->tokens[$offset] ?? null;
        $token = $origin === null ? $this->nextFormatting($node) : (isset($this->claimed[$offset]) ? null : $origin);
        if ($token !== null) {
            $this->claimed[$token[0]] = true;
            [$node->sourceStart, $node->contentStart, $node->sourceEnd, $node->sourceCloseStart] = $token;
            if (isset(HtmlTagSets::FORMATTING[$node->tag()])) {
                $anchors->remember($node);
            }

            return;
        }
        if (isset(HtmlTagSets::FORMATTING[$node->tag()]) && $node->attrs !== []) {
            $anchors->noteClone($node);
        }
        if ($origin !== null) {
            $anchors->noteOrigin($node, $origin[0], $origin[3]);
        }
    }

    /**
     * @param array<string, array<int, int>> $tokens
     */
    private function index(array $tokens): void
    {
        foreach ($tokens as $tag => $positions) {
            if (isset(self::POSITIONAL[$tag])) {
                continue;
            }
            $count = count($positions);
            // A second `a` closes the first, so the limit never applies to it.
            $marked = $tag === 'a' || !isset(HtmlTagSets::FORMATTING[$tag]) || $count <= 4 * self::MAX_MARKED_FORMATTING;
            for ($at = 0; $at < $count; $at += 4) {
                $token = [$positions[$at], $positions[$at + 1], $positions[$at + 2], $positions[$at + 3]];
                if ($marked) {
                    $this->tokens[$token[0]] = $token;
                } else {
                    $this->formatting[$token[0]] = [$tag, $token];
                }
            }
        }
        ksort($this->tokens);
        ksort($this->formatting);
    }

    private function mark(string $html): string
    {
        $marked = '';
        $from = 0;
        foreach ($this->tokens as $start => $token) {
            $marked .= substr($html, $from, $start - $from);
            if ($this->isComment($html, $start)) {
                $marked .= '<!--' . $start . '-->';
                $from = $token[1];

                continue;
            }
            $from = $start + strcspn($html, " \t\n\f\r/>", $start);
            $marked .= substr($html, $start, $from - $start) . ' ' . self::ATTRIBUTE . '="' . $start . '"';
        }

        return $marked . substr($html, $from);
    }

    private function isComment(string $html, int $start): bool
    {
        return in_array($html[$start + 1], ['!', '?', '/'], true);
    }

    /**
     * Whether the two trees have one shape; the offsets are read on the way.
     */
    private function pair(HtmlNode $root, HtmlNode $marked): bool
    {
        $pending = [[[$root], [$marked], -1]];
        while ($pending !== []) {
            [$nodes, $copies, $container] = array_pop($pending);
            if (count($nodes) !== count($copies)) {
                return false;
            }
            foreach ($nodes as $index => $node) {
                $copy = $copies[$index];
                if (!$this->alike($node, $copy)) {
                    return false;
                }
                $inside = $this->readMark($node, $copy, $container);
                if ($node->children !== [] || $copy->children !== []) {
                    $pending[] = [$node->children, $copy->children, $inside];
                }
                if ($node->content !== null || $copy->content !== null) {
                    $pending[] = [$node->content ?? [], $copy->content ?? [], $inside];
                }
            }
        }

        return true;
    }

    private function alike(HtmlNode $node, HtmlNode $copy): bool
    {
        return $node->kind === $copy->kind && $node->foreign === $copy->foreign
            && ($node->isComment() || $node->name === $copy->name);
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\HtmlNode $copy
     * @param int $container
     *
     * @return int The container of the node's children.
     */
    private function readMark(HtmlNode $node, HtmlNode $copy, int $container): int
    {
        $formatting = $node->isElement() && isset(HtmlTagSets::FORMATTING[$node->name]);
        $mark = $copy->isComment() ? $copy->name : $copy->attr(self::ATTRIBUTE);
        if ($mark === null) {
            if ($formatting) {
                $this->containers[spl_object_id($node)] = $container;
            }

            return $container;
        }
        $this->offsets[spl_object_id($node)] = (int)$mark;
        if ($formatting || $node->isComment()) {
            return $container;
        }
        $this->elements[(int)$mark] = $node->name;

        return (int)$mark;
    }

    /**
     * Put each unmarked formatting token in the container its node has: the innermost open element the tree kept, or for a
     * fostered one the element around the table.
     */
    private function queueFormatting(): void
    {
        if ($this->formatting === []) {
            return;
        }
        ksort($this->elements);
        $starts = array_keys($this->elements);
        $next = 0;
        foreach ($this->formatting as $start => [$tag, $token]) {
            while (isset($starts[$next]) && $starts[$next] < $start) {
                $at = $starts[$next++];
                [, $container, $fosters] = $this->enclosing($at);
                $name = $this->elements[$at];
                if ($name === 'form' && $fosters) {
                    continue;
                }
                $fosters = isset(HtmlTagSets::TABLE_CONTEXT[$name]);
                $this->open[] = [$this->tokens[$at][2], $fosters ? $container : $at, $fosters];
            }
            $container = $this->enclosing($start)[1];
            $this->queues[$container][$tag] ??= ['next' => 0, 'tokens' => []];
            $this->queues[$container][$tag]['tokens'][] = $token;
        }
    }

    /**
     * @return array{int, int, bool} The entry of the innermost element still open at the offset.
     */
    private function enclosing(int $offset): array
    {
        while ($this->open !== []) {
            $innermost = $this->open[array_key_last($this->open)];
            if ($innermost[0] > $offset) {
                return $innermost;
            }
            array_pop($this->open);
        }

        return [PHP_INT_MAX, -1, false];
    }

    /**
     * @return array{int, int, int, int}|null
     */
    private function nextFormatting(HtmlNode $node): ?array
    {
        $container = $this->containers[spl_object_id($node)] ?? null;
        if ($container === null || !isset($this->queues[$container][$node->name])) {
            return null;
        }
        $queue = &$this->queues[$container][$node->name];

        return $queue['tokens'][$queue['next']++] ?? null;
    }
}
