<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\CarveNodeError;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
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
     * @var array<string, true> The new path of each node that stands for a replaced one.
     */
    private array $standIns = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic> The losses of the replaced nodes.
     */
    private array $carried = [];

    /**
     * @var array<string, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>> The reported losses of each node by its path.
     */
    private array $losses = [];

    /**
     * @var array<string, true> The path of each lost node.
     */
    private array $lost = [];

    /**
     * @var array<string, true> The path of each node above a loss.
     */
    private array $above = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node> The definitions of the tree by the type and the key.
     */
    private array $definitions = [];

    private bool $hasKeptHardBreak = false;

    /**
     * @var array<string, true> The path of each node and list above an unsaved node. Reported hard breaks in such a list are left out.
     */
    private array $unsaved = [];

    private readonly NodeRead $read;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param SpelledWrite $write
     * @param array<string> $unsaved The paths of nodes that a write with all hard breaks loses. A reported break beside
     *     one, or beside what holds one, is left out.
     */
    public function __construct(
        private readonly Document $tree,
        private readonly Closure $write,
        array $unsaved,
    ) {
        foreach ($unsaved as $path) {
            $at = substr($path, 0, (int)strrpos($path, '/'));
            while ($at !== '' && !isset($this->unsaved[$at])) {
                $this->unsaved[$at] = true;
                $at = substr($at, 0, (int)strrpos($at, '/'));
            }
        }
        $this->read = new NodeRead();
    }

    /**
     * The tree without the nodes that `$diagnostics` name and those at `$silent`, null where no other form stands for one.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param array<string> $silent The paths of the nodes that are lost without a report.
     */
    public function without(array $diagnostics, array $silent): ?Document
    {
        $this->lost = array_fill_keys($silent, true);
        foreach ($diagnostics as $entry) {
            $path = $this->hostPath((string)$entry->path);
            $this->losses[$path][] = $entry;
            $this->lost[$path] = true;
        }
        foreach (array_keys($this->lost) as $path) {
            for ($at = $path; $at !== '' && !isset($this->above[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $this->above[$at] = true;
            }
        }
        foreach ($this->tree->children as $child) {
            if ($child instanceof Node && $this->isDefinition($child)) {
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

        return $this->supplied === [] || !$settled instanceof Document ? null : $settled;
    }

    public function hasKeptHardBreak(): bool
    {
        return $this->hasKeptHardBreak;
    }

    /**
     * The write of the settled tree, with its losses at the paths of the supplied one.
     */
    public function restored(WriteResult $written): WriteResult
    {
        $entries = [];
        $losses = new LossEntry();
        // What stands for a replaced node has no loss of its own: the node is lost.
        $others = array_filter($written->diagnostics, fn (Diagnostic $entry): bool => !$this->isStandIn((string)$entry->path));
        foreach ([...$this->carried, ...$others] as $at => $entry) {
            $path = $at < count($this->carried) ? (string)$entry->path : $this->suppliedPath((string)$entry->path);
            $entries[$entry->code->value . ' ' . $path] ??= $losses->at($entry, $path);
        }

        return new WriteResult($written->source, EntryOrder::sort($this->tree, array_values($entries)));
    }

    private function isStandIn(string $path): bool
    {
        $at = '';
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            $at .= '/' . $segment;
            if (isset($this->standIns[$at])) {
                return true;
            }
        }

        return false;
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
                /** @var array<\MarkupCarve\Carve\Ast\Node> $nodes */
                $nodes = $value;
                $changed = $this->nodes($nodes, "$path/$field", "$at/$field");
                if ($changed !== $nodes) {
                    $changes[$field] = $changed;
                }
            } elseif ($value instanceof Node && isset($this->above["$path/$field"])) {
                $changes[$field] = $this->node($value, "$path/$field", "$at/$field");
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
        [$start, $end] = $this->breaksAtEdges($nodes);
        for ($index = 0; $index < $count; $index += $length) {
            $length = $this->runLength($nodes, $index);
            $run = array_slice($nodes, $index, $length);
            $paths = array_map(static fn (int $next): string => $path . '/' . ($index + $next), array_keys($run));
            $isLost = array_intersect_key(array_flip($paths), $this->lost) !== [];
            // The rounds of a block that stands in no other one end alone.
            $isAlone = !$isLost || $path === '/children' || !$this->isWritable($run[0]);
            $settled = $isAlone ? null : $this->settled($run, $paths[0], $index < $start || $index >= $end);
            foreach ($run as $next => $node) {
                $from = $paths[$next];
                $to = $at . '/' . count($out);
                $moved[$from] = $settled === null ? $to : null;
                if ($settled === null) {
                    $supplied[] = $from;
                    // What stands in a node that was written alone has no other loss.
                    $out[] = $isAlone && isset($this->above[$from]) ? $this->node($node, $from, $to) : $node;
                }
            }
            if ($settled !== null) {
                foreach ($run as $next => $node) {
                    array_push($this->carried, ...$this->lossesIn($node, $paths[$next]));
                }
                foreach (array_keys($settled) as $next) {
                    $this->standIns[$at . '/' . (count($out) + $next)] = true;
                }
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
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic> The reported losses of `$node` and what it holds.
     */
    private function lossesIn(Node $node, string $path): array
    {
        $losses = [];
        $pending = isset($this->above[$path]) ? [[$path, $node]] : [];
        while ($pending !== []) {
            [$at, $host] = array_pop($pending);
            array_push($losses, ...$this->losses[$at] ?? []);
            foreach ($this->read->walkedValues($host) as $field => $value) {
                $nodes = is_array($value) ? $value : ['' => $value];
                foreach ($nodes as $index => $child) {
                    $to = $at . '/' . $field . ($index === '' ? '' : '/' . $index);
                    if ($child instanceof Node && isset($this->above[$to])) {
                        $pending[] = [$to, $child];
                    }
                }
            }
        }

        return $losses;
    }

    private function isDefinition(Node $node): bool
    {
        return $node instanceof LinkReferenceDefinition || $node instanceof Footnote || $node instanceof AbbreviationDef;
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
     * How many nodes from `$index` on are taken together: the writer joins the code or math spans side by side.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $index
     */
    private function runLength(array $nodes, int $index): int
    {
        $first = $nodes[$index];
        $isJoined = $first instanceof Code || $first instanceof Math;
        $length = 1;
        while ($isJoined && isset($nodes[$index + $length]) && $nodes[$index + $length] instanceof $first) {
            $length++;
        }

        return $length;
    }

    /**
     * The index behind the breaks that `$nodes` start with, and that of the first one of those that they end with.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array{int, int}
     */
    private function breaksAtEdges(array $nodes): array
    {
        $end = count($nodes);
        $start = 0;
        while ($start < $end && $this->isBreak($nodes[$start])) {
            $start++;
        }
        while ($end > $start && $this->isBreak($nodes[$end - 1])) {
            $end--;
        }

        return [$start, $end];
    }

    private function isBreak(Node $node): bool
    {
        return $node instanceof SoftBreak || $node instanceof HardBreak;
    }

    /**
     * What the source of `$nodes` alone reads as, null where they have a spelling or something else in the tree is their loss.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path The path of the first one.
     * @param bool $isEdge Whether they are breaks before or behind all else. Only there a break is lost for itself.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function settled(array $nodes, string $path, bool $isEdge): ?array
    {
        $first = $nodes[0];
        if ($first instanceof SoftBreak || $first instanceof HardBreak) {
            return $isEdge ? $this->settledBreak($first, $path) : null;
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
     * Nothing for a lost break, one without its fields where only those are lost, and null for a hard break that stays.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function settledBreak(SoftBreak|HardBreak $break, string $path): ?array
    {
        foreach ($this->losses[$path] ?? [] as $entry) {
            if ((string)$entry->path === $path) {
                if ($break instanceof HardBreak && !isset($this->unsaved[substr($path, 0, (int)strrpos($path, '/'))])) {
                    $this->hasKeptHardBreak = true;

                    return null;
                }

                return [];
            }
        }

        return [$break instanceof HardBreak ? new HardBreak() : new SoftBreak()];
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
        $written = ($this->write)($document, new MovedLayout());
        $isLost = static fn (Diagnostic $entry): bool => str_starts_with((string)$entry->path, $place);
        if (array_filter($written->result->diagnostics, $isLost) === []) {
            return null;
        }

        return array_values(array_filter(
            $this->read->childList($written->source()),
            fn (Node $node): bool => !$this->isDefinition($node),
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
     * What a definition has in common with the references to it. The key of an abbreviation is its text.
     */
    private function nameOf(Node $node): string
    {
        $isAbbreviation = $node instanceof AbbreviationDef || $node instanceof Abbreviation;
        $key = $isAbbreviation ? $node->key : $this->read->foldedKey($node);

        return $this->read->string($node, 'namespace') . ' ' . $key;
    }
}
