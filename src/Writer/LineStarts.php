<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use WeakMap;

/**
 * What opens the first line of a block: the blank inline nodes and the line breaks in front of its first content. Behind the
 * marker of a body a line of a lone CR is blank as well, since the line ending takes the CR (C2-W-016, C2-W-057).
 *
 * @internal
 */
final readonly class LineStarts
{
    /**
     * What `blankEnd()` gave for each node with content in its place. The walk asks again at each level around it.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\InlineContent, array<int, bool|null>>
     */
    private WeakMap $blankEnds;

    /**
     * What `opensWithBreak()` gave for the content of each node.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\InlineContent, array<int, bool>>
     */
    private WeakMap $openings;

    /**
     * @var string What keeps a line without other characters: the line ending takes only the last CR (C2-W-016).
     */
    private const KEPT_CR = '/\r[ \t]*+\r/';

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param bool $inHeading
     * @param bool $takesCr Whether a line of a lone CR is blank.
     */
    public function __construct(private NodeRead $read, public bool $inHeading, private bool $takesCr)
    {
        $this->blankEnds = new WeakMap();
        $this->openings = new WeakMap();
    }

    /**
     * Whether the first of `$nodes` may open with a blank. Most blocks open with a word, so this spares them the full look.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function mayOpenBlank(array $nodes): bool
    {
        $first = $nodes[0] ?? null;
        if ($first instanceof Text) {
            return $first->value === '' || str_contains(" \t\r\n", $first->value[0]);
        }

        return $first !== null && ($this->inner($first) !== null || $this->areBlank([$first]));
    }

    /**
     * Whether each of the inline nodes leaves its line empty.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function areBlank(array $nodes): bool
    {
        return $this->firstContent($nodes, false)[0] === count($nodes);
    }

    /**
     * How many of the inline nodes stand before the first that does not leave its line empty, and whether a CR stands
     * between the last line break and that node.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $behindCr Whether a CR stands before them on their line.
     *
     * @return array{int, bool}
     */
    private function firstContent(array $nodes, bool $behindCr): array
    {
        $count = 0;
        foreach ($nodes as $node) {
            $endsInCr = $this->blankEnd($node, $behindCr);
            if ($endsInCr === null) {
                break;
            }
            $behindCr = $endsInCr;
            $count++;
        }

        return [$count, $behindCr];
    }

    /**
     * `firstContent()`, or the last node with a CR where none of them has content.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $behindCr
     *
     * @return array{int, bool}
     */
    public function firstKept(array $nodes, bool $behindCr): array
    {
        [$content, $behindCr] = $this->firstContent($nodes, $behindCr);
        if ($content < count($nodes) || !$this->takesCr) {
            return [$content, $behindCr];
        }
        for ($at = $content - 1; $at >= 0; $at--) {
            if ($this->holdsCr([$nodes[$at]])) {
                return [$at, false];
            }
        }

        return [$content, $behindCr];
    }

    /**
     * Whether a CR stands on the last line of the blank `$node`, null where the node has content.
     */
    public function blankEnd(InlineContent $node, bool $behindCr): ?bool
    {
        if ($node instanceof Text) {
            return $this->blankTextEnd($node->value, $behindCr);
        }
        if ($node instanceof SoftBreak) {
            return false;
        }
        $inner = $this->inner($node);
        if ($inner === null) {
            return $this->isOmitted($node) ? $behindCr : null;
        }
        $known = $this->blankEnds[$node] ?? [];
        if (!array_key_exists((int)$behindCr, $known)) {
            [$count, $endsInCr] = $this->firstContent($inner, $behindCr);
            $known[(int)$behindCr] = $count === count($inner) ? $endsInCr : null;
            $this->blankEnds[$node] = $known;
        }

        return $known[(int)$behindCr];
    }

    private function blankTextEnd(string $value, bool $behindCr): ?bool
    {
        if (trim($value, " \t\r\n") !== '') {
            return null;
        }
        if (!$this->takesCr) {
            return preg_match('/\r(?!\n)/', $value) === 1 ? null : false;
        }
        $lines = ($behindCr ? "\r" : '') . $value;
        if (preg_match(self::KEPT_CR, $lines) !== 0) {
            return null;
        }

        return str_contains(substr($lines, (int)strrpos($lines, "\n")), "\r");
    }

    /**
     * Whether the writer writes nothing for `$node`, which has a form of its own.
     */
    private function isOmitted(InlineContent $node): bool
    {
        return ($node instanceof Ruby && $node->pairs === [])
            || ($node instanceof Node && ($this->read->isOmittedPair($node) || $this->isOmittedLink($node)));
    }

    /**
     * Whether a ruby without pairs or a reference without content stands in the blank `$nodes`.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function holdsOmitted(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Ruby || $node instanceof Link || $this->holdsOmitted($this->inner($node) ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes Inline nodes that write nothing.
     */
    public function holdsCr(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Text ? str_contains($node->value, "\r") : $this->holdsCr($this->inner($node) ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$node` is a reference without content that the writer leaves out (C2-W-117).
     */
    private function isOmittedLink(Node $node): bool
    {
        return $node instanceof Link && $this->read->writesNothing($node);
    }

    /**
     * Whether `$node` leaves no byte between the nodes beside it.
     */
    private function isNothing(InlineContent $node): bool
    {
        $inner = $this->inner($node);
        if ($inner === null) {
            return ($node instanceof Ruby && $node->pairs === []) || ($node instanceof Node && $this->read->writesNothing($node));
        }
        foreach ($inner as $child) {
            if (!$this->isNothing($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * `$nodes` with the CR that ends a blank text moved to the line feed that opens the next text, so that one text holds
     * the whole line ending.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function withWholeLineEnds(array $nodes): array
    {
        $before = null;
        foreach ($nodes as $at => $node) {
            if ($this->isNothing($node)) {
                continue;
            }
            if ($before !== null) {
                [$last, $text] = $before;
                if (!$node instanceof Text || !str_starts_with($node->value, "\n")) {
                    break;
                }
                $nodes[$last] = $text;
                $node = $this->read->withValue($node, "\r" . $node->value);
                $nodes[$at] = $node;
                $before = null;
            }
            if ($node instanceof Text && str_ends_with($node->value, "\r")) {
                $node = $this->read->withValue($node, substr($node->value, 0, -1));
                $before = [$at, $node];
            }
            if (!$this->areBlank([$node])) {
                break;
            }
        }

        return $nodes;
    }

    /**
     * Whether `OmittedNodes` does not take a heading that holds only `$nodes` for an empty one.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes Blank inline nodes.
     */
    public function holdsUnseenBlank(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (
                $node instanceof Ruby || $node instanceof Link
                || ($node instanceof Text && ($node->metadata !== null || str_contains($node->value, "\n")))
                || $this->holdsUnseenBlank($this->inner($node) ?? [])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a line break stands before the first content of the inline nodes, or opens it.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $behindCr Whether a CR stands before them on their line.
     */
    public function opensWithBreak(array $nodes, bool $behindCr = false): bool
    {
        [$content, $behindCr] = $this->firstKept($nodes, $behindCr);
        $first = $nodes[$content] ?? null;
        if ($first === null) {
            return false;
        }
        for ($at = 0; $at < $content; $at++) {
            if ($this->breaksLine($nodes[$at])) {
                return true;
            }
        }

        if ($first instanceof Text) {
            return $this->openingBreaks($first->value, $behindCr) > 0;
        }
        $known = $this->openings[$first] ?? [];
        if (!isset($known[(int)$behindCr])) {
            $known[(int)$behindCr] = $this->opensWithBreak($this->inner($first) ?? [], $behindCr);
            $this->openings[$first] = $known;
        }

        return $known[(int)$behindCr];
    }

    /**
     * The length of the blank lines that open `$value`. A CR in front of a line feed is part of the line ending.
     */
    public function openingBreaks(string $value, bool $behindCr): int
    {
        $lead = $behindCr ? "\r" : '';
        $blank = $lead . substr($value, 0, strspn($value, " \t\r\n"));
        if ($this->takesCr && strlen($blank) === strlen($lead . $value)) {
            // The last CR can stand on the line of the content behind `$value`.
            $blank = substr($blank, 0, (int)strrpos($blank, "\r"));
        }
        if (preg_match($this->takesCr ? self::KEPT_CR : '/\r(?!\n)/', $blank, $match, PREG_OFFSET_CAPTURE) === 1) {
            $blank = substr($blank, 0, $match[0][1]);
        }
        $break = strrpos($blank, "\n");

        return $break === false ? 0 : $break + 1 - strlen($lead);
    }

    /**
     * Whether the blank `$node` starts a line.
     */
    public function breaksLine(InlineContent $node): bool
    {
        if ($node instanceof Text) {
            return str_contains($node->value, "\n");
        }
        foreach ($this->inner($node) ?? [] as $child) {
            if ($this->breaksLine($child)) {
                return true;
            }
        }

        return $node instanceof SoftBreak;
    }

    /**
     * The inline content that the writer writes in the place of `$node`, null where it has a form of its own.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public function inner(InlineContent $node): ?array
    {
        return match (true) {
            $node instanceof SmallCaps => $node->children,
            $node instanceof InlineExtension && !$this->read->spellsExtension($node) => $node->fallback ?? $node->children,
            default => null,
        };
    }
}
