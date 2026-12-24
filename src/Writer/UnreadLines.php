<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;

/**
 * The lines of a leaf that hold unread extension sources (`UnreadSources`), each as a paragraph of one document. A write of
 * it settles them at once, where a write of the leaf settles one source per round (carve#8645).
 *
 * @internal
 */
final class UnreadLines
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\Node\Paragraph>
     */
    private array $paragraphs = [];

    /**
     * @var list<array{string, int}> The path of the list and the index in it that each paragraph starts at.
     */
    private array $starts = [];

    /**
     * @var array<string, true> The paths of the sources in the lines.
     */
    private array $sources = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, list<string>> $missing The paths of the sources by leaf path.
     */
    public function __construct(private readonly NodeRead $read, private readonly Document $tree, array $missing)
    {
        foreach ($missing as $leaf => $paths) {
            if (count($paths) > 1) {
                $this->leaf((string)$leaf, $paths);
            }
        }
    }

    /**
     * Null where no leaf has more than one such line.
     */
    public function document(): ?Document
    {
        if ($this->paragraphs === []) {
            return null;
        }
        // A source can read back only with the definition of its label or abbreviation.
        $definitions = array_filter(
            $this->tree->children,
            static fn (BlockContent $child): bool => $child instanceof LinkReferenceDefinition || $child instanceof AbbreviationDef,
        );

        return new Document([...$this->paragraphs, ...array_values($definitions)], extensions: $this->tree->extensions);
    }

    /**
     * The losses of the sources that the written lines lost, by their path in the tree.
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(WriteResult $written, UnreadSources $sources): array
    {
        $losses = [];
        foreach ($written->diagnostics as $entry) {
            $segments = explode('/', (string)$entry->path);
            $place = $this->starts[(int)($segments[2] ?? -1)] ?? null;
            if ($entry->code->value !== 'structure-unspellable' || count($segments) < 5 || $place === null) {
                continue;
            }
            [$list, $start] = $place;
            $segments[4] = (string)($start + (int)$segments[4]);
            $path = $list . '/' . implode('/', array_slice($segments, 4));
            if (isset($this->sources[$path])) {
                $losses[$path] = $sources->loss($path);
            }
        }

        return $losses;
    }

    /**
     * @param string $leaf
     * @param list<string> $paths
     */
    private function leaf(string $leaf, array $paths): void
    {
        $slots = [];
        foreach ($paths as $path) {
            [, $slot, $at] = explode('/', substr($path, strlen($leaf)), 4);
            $slots[$slot][(int)$at][] = $path;
        }
        $node = $this->nodeAt($leaf);
        foreach ($slots as $slot => $places) {
            $lines = $this->lines($node === null ? [] : $this->read->nodes($node, (string)$slot) ?? [], $places);
            if (count($lines) < 2) {
                continue;
            }
            foreach ($lines as $start => $line) {
                $this->paragraphs[] = new Paragraph($line);
                $this->starts[] = [$leaf . '/' . $slot, $start];
            }
            foreach (array_merge(...$places) as $path) {
                $this->sources[$path] = true;
            }
        }
    }

    /**
     * The runs between two soft breaks that hold one of `$places`, by the index of their first node.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, list<string>> $places
     *
     * @return array<int, list<\MarkupCarve\Carve\Ast\Node&\MarkupCarve\Carve\Ast\InlineContent>>
     */
    private function lines(array $nodes, array $places): array
    {
        $lines = [];
        $line = [];
        $start = 0;
        $holds = false;
        foreach ([...array_values($nodes), new SoftBreak()] as $at => $node) {
            if ($node instanceof SoftBreak) {
                if ($holds) {
                    $lines[$start] = $line;
                }
                $line = [];
                $start = $at + 1;
                $holds = false;
            } elseif ($node instanceof InlineContent) {
                $line[] = $node;
                $holds = $holds || isset($places[$at]);
            }
        }

        return $lines;
    }

    private function nodeAt(string $path): ?Node
    {
        $found = $this->tree;
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            $found = $found instanceof Node ? $this->read->fieldValues($found)[$segment] ?? null : $found[$segment] ?? null;
            if (!$found instanceof Node && !is_array($found)) {
                return null;
            }
        }

        return $found instanceof Node ? $found : null;
    }
}
