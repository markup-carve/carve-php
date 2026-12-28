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

/**
 * What opens the first line of a block: the blank inline nodes and the line breaks in front of its first content.
 *
 * @internal
 */
final class LineStarts
{
    public function __construct(private readonly NodeRead $read, public readonly bool $inHeading)
    {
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
        foreach ($nodes as $node) {
            $isBlank = match (true) {
                $node instanceof Text => trim($this->inHeading ? str_replace("\r\n", "\n", $node->value) : $node->value, " \t\n") === '',
                $node instanceof Ruby => $this->inHeading && $node->pairs === [],
                $node instanceof SoftBreak => true,
                $node instanceof SmallCaps => $this->areBlank($node->children),
                $node instanceof InlineExtension => !$this->read->spellsExtension($node)
                    && $this->areBlank($node->fallback ?? $node->children),
                default => $node instanceof Node
                    && ($this->read->isOmittedPair($node) || ($this->inHeading && $this->isOmittedLink($node))),
            };
            if (!$isBlank) {
                return false;
            }
        }

        return true;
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
     */
    public function opensWithBreak(array $nodes): bool
    {
        $hasBreak = false;
        foreach ($nodes as $node) {
            if (!$this->areBlank([$node])) {
                return $hasBreak || ($node instanceof Text
                    ? $this->openingBreaks($node->value) > 0 : $this->opensWithBreak($this->inner($node) ?? []));
            }
            $hasBreak = $hasBreak || $this->breaksLine($node);
        }

        return false;
    }

    /**
     * The length of the line breaks that open `$value`, with the blanks in front of them. In a heading a CR in front of a
     * line feed is part of the line ending.
     */
    public function openingBreaks(string $value): int
    {
        $lead = substr($value, 0, strspn($value, $this->inHeading ? " \t\r\n" : " \t\n"));
        if (preg_match('/\r(?!\n)/', $lead, $match, PREG_OFFSET_CAPTURE) === 1) {
            $lead = substr($lead, 0, $match[0][1]);
        }
        $last = strrpos($lead, "\n");

        return $last === false ? 0 : $last + 1;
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
