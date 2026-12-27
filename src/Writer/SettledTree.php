<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\CarveNodeError;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * A tree in which each lost node stands as what its own source reads as, and the way back to the paths of the supplied one.
 *
 * @phpstan-import-type SpelledWrite from \MarkupCarve\Carve\Writer\MovedLayout
 *
 * @internal
 */
final class SettledTree
{
    /**
     * @var array<string, array<int, string>> The supplied path of each node of a changed list, by the new path of the list.
     */
    private array $supplied = [];

    /**
     * @var array<string, string|null> The new path of each node of a changed list by its supplied one, null for a replaced node.
     */
    private array $moved = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic> The losses of the replaced nodes.
     */
    private array $carried = [];

    /**
     * @var array<string, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>> The losses of each node by its path.
     */
    private array $losses = [];

    /**
     * @var array<string, true> The path of each node above a loss.
     */
    private array $above = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node> The definitions of the tree by the type and the key.
     */
    private array $definitions = [];

    private readonly NodeRead $read;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param SpelledWrite $write
     */
    public function __construct(private readonly Document $tree, private readonly Closure $write)
    {
        $this->read = new NodeRead();
    }

    /**
     * The tree without the nodes that `$diagnostics` name, null where no other form stands for one of them.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function without(array $diagnostics): ?Document
    {
        foreach ($diagnostics as $entry) {
            $path = $this->hostPath((string)$entry->path);
            $this->losses[$path][] = $entry;
            for ($at = $path; $at !== '' && !isset($this->above[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $this->above[$at] = true;
            }
        }
        foreach ($this->tree->children as $child) {
            if ($child instanceof LinkReferenceDefinition || $child instanceof Footnote) {
                $this->definitions[$this->nameOf($child)] ??= $child instanceof Footnote
                    ? $child->withChildren([new Paragraph([new Text('x')])]) : $child;
            }
        }
        try {
            $settled = $this->node($this->tree, '', '');
        } catch (CarveNodeError|InvalidArgumentException) {
            // The parent cannot hold what stands for the node.
            return null;
        }

        return $this->carried === [] || !$settled instanceof Document ? null : $settled;
    }

    /**
     * The write of the settled tree, with its losses at the paths of the supplied one.
     */
    public function restored(WriteResult $written): WriteResult
    {
        $entries = [];
        $losses = new LossEntry();
        foreach ([...$this->carried, ...$written->diagnostics] as $at => $entry) {
            $path = $at < count($this->carried) ? (string)$entry->path : $this->suppliedPath((string)$entry->path);
            $entries[$entry->code->value . ' ' . $path] ??= $losses->at($entry, $path);
        }

        return new WriteResult($written->source, EntryOrder::sort($this->tree, array_values($entries)));
    }

    private function suppliedPath(string $path): string
    {
        $supplied = '';
        $at = '';
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            $supplied = $this->supplied[$at][(int)$segment] ?? $supplied . '/' . $segment;
            $at .= '/' . $segment;
        }

        return $supplied;
    }

    /**
     * The path in the settled tree of the node at `$path`, null for a replaced one and what it holds.
     */
    public function settledPath(string $path): ?string
    {
        $supplied = '';
        $settled = '';
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            $supplied .= '/' . $segment;
            $settled = array_key_exists($supplied, $this->moved) ? $this->moved[$supplied] : $settled . '/' . $segment;
            if ($settled === null) {
                return null;
            }
        }

        return $settled;
    }

    /**
     * The path of the innermost node on `$path`.
     */
    private function hostPath(string $path): string
    {
        $at = $this->tree;
        $host = '';
        $here = '';
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $here .= '/' . $step;
            $at = is_array($at) ? $at[$step] ?? null : (is_object($at) ? $at->{$step} ?? null : null);
            if ($at instanceof Node) {
                $host = $here;
            }
        }

        return $host;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path The path in the supplied tree.
     * @param string $at The path in the settled one.
     */
    private function node(Node $node, string $path, string $at): Node
    {
        $changes = [];
        foreach ($this->read->walkedValues($node) as $field => $value) {
            if (is_array($value) && array_is_list($value) && isset($value[0]) && $value[0] instanceof Node) {
                $changed = $this->nodes($value, "$path/$field", "$at/$field");
                if ($changed !== $value) {
                    $changes[$field] = $changed;
                }
            }
        }

        return $changes === [] ? $node : $this->read->with($node, $changes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param string $at
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $nodes, string $path, string $at): array
    {
        $out = [];
        $supplied = [];
        $moved = [];
        $count = count($nodes);
        for ($index = 0; $index < $count; $index += $length) {
            $length = $this->runLength($nodes, $index);
            $run = array_slice($nodes, $index, $length);
            $losses = $this->lossesOf($path, $index, $length);
            // The rounds of a block that stands in no other one end alone.
            $isAlone = $losses === [] || $path === '/children' || !$this->isWritable($run[0]);
            $settled = $isAlone ? null : $this->settled($run, $index === 0 || $index + $length === $count);
            foreach ($run as $next => $node) {
                $from = $path . '/' . ($index + $next);
                $to = $at . '/' . count($out);
                $moved[$from] = $settled === null ? $to : null;
                if ($settled === null) {
                    $supplied[] = $from;
                    // What stands in a node that was written alone has no other loss.
                    $out[] = $isAlone && isset($this->above[$from]) ? $this->node($node, $from, $to) : $node;
                }
            }
            if ($settled !== null) {
                array_push($this->carried, ...$losses);
                array_push($out, ...$settled);
                array_push($supplied, ...array_fill(0, count($settled), $path . '/' . $index));
            }
        }
        if ($out !== $nodes) {
            $this->supplied[$at] = $supplied;
            $this->moved += $moved;
        }

        return $out;
    }

    /**
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic> The losses of the `$length` nodes from `$index` on.
     */
    private function lossesOf(string $path, int $index, int $length): array
    {
        $losses = [];
        for ($at = $index; $at < $index + $length; $at++) {
            array_push($losses, ...$this->losses[$path . '/' . $at] ?? []);
        }

        return $losses;
    }

    /**
     * Whether a source with `$node` alone tells what is lost: the spelling of a text depends on what stands beside it, and
     * a block with content is lost by what stands in it.
     */
    private function isWritable(Node $node): bool
    {
        return !$node instanceof Text
            && ($node instanceof InlineContent || ($node instanceof BlockContent && $this->read->walkedValues($node) === []));
    }

    /**
     * How many nodes from `$index` on are written together: the writer joins the code or math spans side by side.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $index
     */
    private function runLength(array $nodes, int $index): int
    {
        $length = 1;
        if ($nodes[$index] instanceof Code || $nodes[$index] instanceof Math) {
            while (($nodes[$index + $length] ?? null) instanceof $nodes[$index]) {
                $length++;
            }
        }

        return $length;
    }

    /**
     * What the source of `$nodes` alone reads as, null where they have a spelling or something else in the tree is their loss.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $isEdge Whether they stand first or last. Only there a break is lost for itself.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function settled(array $nodes, bool $isEdge): ?array
    {
        $first = $nodes[0];
        if ($first instanceof SoftBreak || $first instanceof HardBreak) {
            return $isEdge ? [] : null;
        }
        if (!$first instanceof InlineContent) {
            return $this->readAlone($nodes, $nodes, '/children/0');
        }
        // The paragraph can be lost for itself, as one with an image alone is.
        $inlines = array_values(array_filter($nodes, static fn (Node $node): bool => $node instanceof InlineContent));
        $back = $this->readAlone([new Paragraph($inlines)], $nodes, '/children/0/children/');
        if ($back === null || $back === []) {
            return $back;
        }

        return count($back) === 1 && $back[0] instanceof Paragraph ? $this->read->childList($back[0]) : null;
    }

    /**
     * What the source of `$blocks` reads as beside the definitions of `$nodes`, null where no loss stands at `$place`.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $blocks
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $place
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private function readAlone(array $blocks, array $nodes, string $place): ?array
    {
        $all = [...$blocks, ...$this->definitionsOf($nodes)];
        $children = array_values(array_filter($all, static fn (Node $node): bool => $node instanceof BlockContent));
        $document = new Document($children, extensions: $this->tree->extensions);
        $written = ($this->write)($document, new MovedLayout(static fn (string $path): ?string => null));
        $isLost = static fn (Diagnostic $entry): bool => str_starts_with((string)$entry->path, $place);
        if (array_filter($written->result->diagnostics, $isLost) === []) {
            return null;
        }

        return array_values(array_filter(
            $this->read->childList($written->source()),
            static fn (Node $node): bool => !$node instanceof LinkReferenceDefinition && !$node instanceof Footnote,
        ));
    }

    /**
     * The definitions that `$nodes` and those in them refer to.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function definitionsOf(array $nodes): array
    {
        $found = [];
        while ($nodes !== []) {
            $node = array_pop($nodes);
            $name = $this->nameOf($node);
            if (isset($this->definitions[$name])) {
                $found[$name] = $this->definitions[$name];
            }
            array_push($nodes, ...$this->read->childList($node));
        }

        return array_values($found);
    }

    /**
     * What a definition has in common with the references to it, whose keys can have other letter cases.
     */
    private function nameOf(Node $node): string
    {
        return $this->read->string($node, 'namespace') . ' ' . mb_strtolower((string)$this->read->string($node, 'key'));
    }
}
