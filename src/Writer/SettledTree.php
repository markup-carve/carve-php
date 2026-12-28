<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\CarveNodeError;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListNode;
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
     * @var array<string, true> The path of each node and list above a node that is lost without a report.
     */
    private array $costly = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node> The definitions of the tree by the type and the key.
     */
    private array $definitions = [];

    private bool $hasKeptHardBreak = false;

    /**
     * How many losses the write of the supplied tree names at a node above only.
     */
    private int $unnamed = 0;

    /**
     * @var array<string, true> The path of each node and list above an unsaved node. Reported hard breaks in such a list are left out.
     */
    private array $unsaved = [];

    /**
     * The block whose content is walked, null outside of the ones whose texts have another form.
     */
    private Paragraph|Heading|CellParagraph|null $leaf = null;

    private readonly NodeRead $read;

    private readonly SettledText $text;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param SpelledWrite $write
     * @param array<string> $unsaved The paths of nodes that a write with all hard breaks loses. A reported break beside
     *     one, or beside what holds one, is left out.
     * @param bool $hasCited Whether the tree holds a copied citation. Its brackets can take a text beside them in, so no
     *     line is split there.
     */
    public function __construct(
        private readonly Document $tree,
        private readonly Closure $write,
        array $unsaved,
        private readonly bool $hasCited,
    ) {
        foreach ($unsaved as $path) {
            $at = substr($path, 0, (int)strrpos($path, '/'));
            while ($at !== '' && !isset($this->unsaved[$at])) {
                $this->unsaved[$at] = true;
                $at = substr($at, 0, (int)strrpos($at, '/'));
            }
        }
        $this->read = new NodeRead();
        $this->text = new SettledText();
    }

    /**
     * The tree without the nodes that `$diagnostics` name and those at `$silent`, null where no other form stands for one.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param array<string> $silent The paths of the nodes that are lost without a report.
     */
    public function without(array $diagnostics, array $silent): ?Document
    {
        $silent = array_fill_keys($silent, true);
        $this->lost = $silent;
        foreach (array_keys($silent) as $path) {
            $this->addAbove($path, $this->costly);
        }
        foreach ($diagnostics as $entry) {
            $path = $this->hostPath((string)$entry->path);
            $this->losses[$path][] = $entry;
            $this->lost[$path] = true;
        }
        $this->addLineLosses($silent);
        foreach (array_keys($this->lost) as $path) {
            $this->addAbove($path, $this->above);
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

    /**
     * @param array<string, true> $silent The paths of the nodes that are lost without a report.
     */
    private function addLineLosses(array $silent): void
    {
        if ($this->hasCited) {
            return;
        }
        foreach ((new LineLosses())->in($this->tree) as $path => $entries) {
            $this->lost[$path] = true;
            // The report of a node covers its fields, and that of a field no other one.
            $named = array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $this->losses[$path] ?? []);
            foreach (in_array($path, $named, true) ? [] : $entries as $entry) {
                if (!in_array((string)$entry->path, $named, true)) {
                    $this->losses[$path][] = $entry;
                    $this->unnamed += isset($silent[$path]) ? 0 : 1;
                }
            }
        }
    }

    /**
     * @param string $path
     * @param array<string, true> $paths Gets `$path` and each one above it.
     */
    private function addAbove(string $path, array &$paths): void
    {
        for ($at = $path; $at !== '' && !isset($paths[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
            $paths[$at] = true;
        }
    }

    public function hasKeptHardBreak(): bool
    {
        return $this->hasKeptHardBreak;
    }

    /**
     * How many losses the write of the supplied tree names at a node above only.
     */
    public function unnamed(): int
    {
        return $this->unnamed;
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
        return $this->settledParts($nodes, $path, new SettledList($at))[0];
    }

    /**
     * The blocks that stand for `$node`, several where its source has a blank line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path The path in the supplied tree.
     * @param \MarkupCarve\Carve\Writer\SettledList $list The settled list that takes the blocks.
     * @param string $at The path of that list.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function blocks(Node $node, string $path, SettledList $list, string $at): array
    {
        if ($this->hasCited) {
            return [$this->node($node, $path, $list->next())];
        }
        $around = $this->leaf;
        if ($node instanceof Paragraph || $node instanceof Heading || $node instanceof CellParagraph) {
            $this->leaf = $node;
        } elseif ($node instanceof BlockContent) {
            $this->leaf = null;
        }
        try {
            // A blank line ends the caption too.
            $isSplittable = ($node instanceof Heading || ($node instanceof Paragraph && $node->caption === null))
                && !str_ends_with($at, '/caption/children');
            if (!$isSplittable) {
                $settled = $this->node($node, $path, $list->next());

                return [$settled instanceof ListNode ? $this->spaced($settled, $path) : $settled];
            }
            $content = new SettledList($list->next() . '/children', $at, $list->count());
            $parts = $this->settledParts($this->read->childList($node), "$path/children", $content);
            $first = $parts[0] === $node->children ? $node : $this->read->with($node, ['children' => $parts[0]]);
            $blocks = [$first];
            foreach (array_slice($parts, 1) as $part) {
                $inlines = array_filter($part, static fn (Node $child): bool => $child instanceof InlineContent);
                $blocks[] = new Paragraph(array_values($inlines));
            }

            return $blocks;
        } finally {
            $this->leaf = $around;
        }
    }

    /**
     * `$list` with the spacing that it reads as where its own is lost: one item of one block reads as tight.
     */
    private function spaced(ListNode $list, string $path): ListNode
    {
        $isOneBlock = count($list->children) === 1 && count($this->read->childList($list->children[0])) === 1;
        if (!$isOneBlock || $list->spacing !== ListSpacing::Loose) {
            return $list;
        }
        foreach ($this->losses[$path] ?? [] as $entry) {
            if ((string)$entry->path === $path . '/spacing') {
                $this->carried[] = $entry;

                return $list->withSpacing(ListSpacing::Tight);
            }
        }

        return $list;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\SettledList $list Gets what stands for `$nodes`.
     *
     * @return array<int, array<\MarkupCarve\Carve\Ast\Node>>
     */
    private function settledParts(array $nodes, string $path, SettledList $list): array
    {
        $moved = [];
        $count = count($nodes);
        $at = $list->path();
        [$start, $end] = $this->breaksAtEdges($nodes);
        for ($index = 0; $index < $count; $index += $length) {
            $isEdge = $index < $start || $index >= $end;
            $length = $this->runLength($nodes, $index, !$isEdge && $list->canSplit());
            $run = array_slice($nodes, $index, $length);
            $paths = array_map(static fn (int $next): string => $path . '/' . ($index + $next), array_keys($run));
            $isLost = array_intersect_key(array_flip($paths), $this->lost) !== [];
            // The rounds of a block that stands in no other one end alone.
            $isAlone = !$isLost || $path === '/children' || !$this->isWritable($run[0]);
            $settled = null;
            if ($isLost && $run[0] instanceof Text) {
                $settled = $this->settledText($run[0], $list, [$index <= $start, $index + 1 >= $end], isset($this->costly[$path]));
            } elseif (!$isAlone) {
                $settled = $this->settled($run, $paths[0], $isEdge);
            }
            if (!$list->canSplit() && in_array(null, $settled ?? [], true)) {
                $settled = null;
            }
            if ($settled === null) {
                foreach ($run as $next => $node) {
                    $from = $paths[$next];
                    $moved[$from] = $list->next();
                    // What stands in a node that was written alone has no other loss.
                    $blocks = $isAlone && isset($this->above[$from]) ? $this->blocks($node, $from, $list, $at) : [$node];
                    foreach ($blocks as $block) {
                        $list->add($block, $from);
                    }
                }

                continue;
            }
            foreach ($run as $next => $node) {
                $moved[$paths[$next]] = null;
                array_push($this->carried, ...$this->lossesIn($node, $paths[$next]));
            }
            $this->addStandIns($settled, $paths[0], $list);
        }
        $parts = $list->parts();
        if ($parts !== [$nodes]) {
            // A list that is settled for other losses again takes its later paths.
            foreach ($list->supplied() as $place => $supplied) {
                $this->supplied[$place] = $supplied;
            }
            $this->moved += $moved;
        }

        return $parts;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|null> $settled Null for a blank line.
     * @param string $path The supplied path that they stand for.
     * @param \MarkupCarve\Carve\Writer\SettledList $list
     */
    private function addStandIns(array $settled, string $path, SettledList $list): void
    {
        foreach ($settled as $node) {
            if ($node === null) {
                $list->split();
            } else {
                $this->standIns[$list->next()] = true;
                $list->add($node, $path);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Text $text
     * @param \MarkupCarve\Carve\Writer\SettledList $list
     * @param array{bool, bool} $edges Whether it is the first and the last content of its block.
     * @param bool $isCostly Whether its block loses a node without a report. Only there the first blanks are left out.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|null>|null
     */
    private function settledText(Text $text, SettledList $list, array $edges, bool $isCostly): ?array
    {
        if ($this->leaf instanceof CellParagraph) {
            $inCell = $this->text->inCell($text);

            return $inCell === null ? null : [$inCell];
        }

        if ($this->leaf === null) {
            return null;
        }

        $isFirst = $list->canSplit() && ($edges[0] || $list->isAtStart());
        $isIndented = $list->canSplit() && $list->isAtLineStart() && ($isCostly || !$list->isEmpty());
        $flush = $isIndented ? $this->text->withoutIndent($text) : $text;

        return $this->text->lines($flush, $isFirst, $list->canSplit() && $edges[1])
            ?? ($flush === $text ? null : ($flush->value === '' ? [] : [$flush]));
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
     * How many nodes from `$index` on are taken together: the writer joins the code or math spans side by side, and the soft
     * breaks behind a break make a blank line.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $index
     * @param bool $canSplit Whether a blank line can stand there.
     */
    private function runLength(array $nodes, int $index, bool $canSplit): int
    {
        $first = $nodes[$index];
        $next = match (true) {
            $first instanceof Code, $first instanceof Math => $first::class,
            $canSplit && $this->isBreak($first) => SoftBreak::class,
            default => null,
        };
        $length = 1;
        while ($next !== null && ($nodes[$index + $length] ?? null) instanceof $next) {
            $length++;
        }

        return $length;
    }

    /**
     * The index behind the breaks and blank texts that `$nodes` start with, and that of the first one of those that they end with.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array{int, int}
     */
    private function breaksAtEdges(array $nodes): array
    {
        $end = count($nodes);
        $start = 0;
        while ($start < $end && $this->isBreakOrBlank($nodes[$start])) {
            $start++;
        }
        while ($end > $start && $this->isBreakOrBlank($nodes[$end - 1])) {
            $end--;
        }

        return [$start, $end];
    }

    private function isBreakOrBlank(Node $node): bool
    {
        return $this->isBreak($node) || (!$this->hasCited && $node instanceof Text && trim($node->value, " \t") === ''
            && !$this->read->hasAny($node, LineEndBlanks::KEEPING_FIELDS));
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
     * @return array<\MarkupCarve\Carve\Ast\Node|null>|null Null in the list for a blank line.
     */
    private function settled(array $nodes, string $path, bool $isEdge): ?array
    {
        $first = $nodes[0];
        if ($first instanceof SoftBreak || $first instanceof HardBreak) {
            if (count($nodes) > 1) {
                return $first instanceof HardBreak ? [new HardBreak(), null] : [null];
            }

            return $isEdge ? $this->settledBreak($first, $path) : $this->withoutFields($first, $path);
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

        $settled = [];
        foreach ($back as $at => $block) {
            if (!$block instanceof Paragraph) {
                return null;
            }
            array_push($settled, ...($at === 0 ? [] : [null]), ...$this->read->childList($block));
        }

        return $settled;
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
     * `$break` without its fields, null where it is lost or stands beside a copied citation.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function withoutFields(SoftBreak|HardBreak $break, string $path): ?array
    {
        $own = array_filter($this->losses[$path] ?? [], static fn (Diagnostic $entry): bool => (string)$entry->path === $path);

        return $this->hasCited || $own !== [] ? null : [$break instanceof HardBreak ? new HardBreak() : new SoftBreak()];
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
        // A blank line in an image is reported at the document, since the source has a block more.
        $isLost = fn (Diagnostic $entry): bool => str_starts_with((string)$entry->path, $place)
            || ((string)$entry->path === '' && !$this->hasCited);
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
