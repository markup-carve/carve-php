<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-159: a snippet value is one line. The writer writes a tree with a space in place of each line break of a value, so
 * its readback compares what was written. Each break is reported at its own path (C2-W-124).
 *
 * @internal
 */
final class SnippetLines
{
    /**
     * @var array<string, bool> The slots with no place in the source.
     */
    private const UNWRITTEN = ['longDescription' => true, 'short' => true, 'metadata' => true];

    /**
     * The replaced nodes by path: type, lost field, and the path of the extension whose fallback holds it.
     *
     * @var array<string, array{string, string|null, string|null}>
     */
    private array $replaced = [];

    /**
     * @var array<string, array<int>> The indexes of the blanks before a soft break, by the path of their list.
     */
    private array $removed = [];

    /**
     * @var array<string, true> The paths of the extensions with a source whose fallback holds a break.
     */
    private array $kept = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, true> $failed The paths of the extensions known to be written as their fallback (C2-X-049).
     */
    public function __construct(private readonly NodeRead $read, private readonly array $failed = [])
    {
    }

    /**
     * The children of the root with each value on one line, which the caller copies the root with; null where every
     * value is one line already.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    public function children(Node $tree): ?array
    {
        $children = $this->read->childList($tree);
        foreach ($children as $at => $child) {
            if ($child instanceof SnippetDefinition) {
                $children[$at] = $this->definition($child, '/children/' . $at);
            }
        }

        return $this->replaced === [] ? null : $children;
    }

    public function layout(?Layout $layout): ?Layout
    {
        return LineEndBlanks::remapLayout($layout, $this->removed);
    }

    /**
     * The extensions with a break in their fallback that `$entries`, at their supplied places, report as lost.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string, true>
     */
    public function refused(array $entries): array
    {
        return $this->kept === [] ? [] : array_intersect_key($this->kept, $this->lostPaths($entries));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string, true>
     */
    private function lostPaths(array $entries): array
    {
        $lost = [];
        foreach ($entries as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $lost[(string)$entry->path] = true;
            }
        }

        return $lost;
    }

    /**
     * The losses of the written tree at their places in the supplied one, with those of the breaks.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(array $entries): array
    {
        $w = new State([], false, false);
        $lost = $this->lostPaths($entries);
        foreach ($entries as $entry) {
            if ($entry->path !== null && $this->isReported($entry->path)) {
                continue;
            }
            $path = $entry->path === null ? null : $this->suppliedPath($entry->path);
            $w->losses[] = $path === $entry->path ? $entry
                : new Diagnostic(new RecordCode($entry->code->value), $entry->severity, $entry->channel, $entry->message, $path);
        }
        foreach ($this->replaced as $path => [$type, $field, $holder]) {
            // The fallback of an extension is written only where its source is lost.
            if ($holder === null || isset($lost[$holder])) {
                $w->lose($this->suppliedPath((string)$path), $type, $field);
            }
        }

        return $w->losses;
    }

    /**
     * `LineEndBlanks::suppliedPath()` for sorted lists. Each index after the list `$gone` moves by one more, so the number of
     * dropped texts before a step is found by halving.
     */
    private function suppliedPath(string $path): string
    {
        if ($this->removed === []) {
            return $path;
        }
        $supplied = '';
        foreach ($path === '' ? [] : explode('/', substr($path, 1)) as $step) {
            $gone = ctype_digit($step) ? $this->removed[$supplied] ?? [] : [];
            $before = 0;
            for ($end = count($gone); $before < $end;) {
                $middle = intdiv($before + $end, 2);
                if ($gone[$middle] - $middle <= (int)$step) {
                    $before = $middle + 1;
                } else {
                    $end = $middle;
                }
            }
            $supplied .= '/' . ($before === 0 ? $step : (int)$step + $before);
        }

        return $supplied;
    }

    /**
     * Whether a loss at `$path` is that of a replaced node.
     */
    private function isReported(string $path): bool
    {
        return isset($this->replaced[$path]) || (str_ends_with($path, '/value') && isset($this->replaced[substr($path, 0, -6)]));
    }

    private function definition(SnippetDefinition $node, string $path): Node
    {
        if (!$this->holdsBreak($node)) {
            return $node;
        }
        $removed = [];
        $trimmed = LineEndBlanks::below($node, $path, $removed, ['metadata']);
        $before = count($this->replaced);
        $nodes = $this->spaced($this->read->childList($trimmed), $path . '/children', null, true);
        if (count($this->replaced) === $before) {
            return $node;
        }
        foreach ($removed as $slot => $gone) {
            sort($gone);
            $this->removed[$slot] = $gone;
        }

        return $this->read->withChildren($trimmed, $nodes);
    }

    private function holdsBreak(Node $node): bool
    {
        foreach ($this->read->nodeLists($node) as $nodes) {
            foreach ($nodes as $child) {
                if ($this->isBroken($child) || $this->holdsBreak($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isBroken(Node $node): bool
    {
        return $node instanceof SoftBreak || $node instanceof HardBreak || ($node instanceof Text && str_contains($node->value, "\n"));
    }

    /**
     * `$nodes` with a space in place of each line break, in any slot that is written. A hard break at the end of a value is
     * a backslash there.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param string|null $holder
     * @param bool $isValue
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function spaced(array $nodes, string $path, ?string $holder, bool $isValue = false): array
    {
        $kept = $isValue ? $this->endBreak($nodes) : null;
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            if (!$this->isBroken($node)) {
                $nodes[$at] = $this->below($node, $here, $holder);
            } elseif ($at !== $kept) {
                $isText = $node instanceof Text;
                $this->replaced[$here] = [Kinds::name($node), $isText ? 'value' : null, $holder];
                $nodes[$at] = $isText ? $this->read->withValue($node, str_replace("\n", ' ', $node->value)) : $this->read->text(' ');
            }
        }

        return $nodes;
    }

    private function below(Node $node, string $path, ?string $holder): Node
    {
        // A group is written as its `raw`.
        if ($node instanceof CitationGroup) {
            return $node;
        }
        $isFallback = $node instanceof InlineExtension && str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR);
        if ($isFallback && $node->source !== null && !isset($this->failed[$path])) {
            if ($this->holdsBreak($node)) {
                $this->kept[$path] = true;
            }

            return $node;
        }
        foreach ($this->read->nodeLists($node) as $key => $nodes) {
            if ($nodes !== [] && !isset(self::UNWRITTEN[$key]) && (!$isFallback || $key === 'fallback')) {
                $spaced = $this->spaced($nodes, $path . '/' . $key, $isFallback ? $path : $holder);
                if ($spaced !== $nodes) {
                    $node = $this->read->with($node, [$key => $spaced]);
                }
            }
        }

        return $node;
    }

    /**
     * The place of the hard break that ends a value. An empty text behind it writes nothing. A line comment would take the
     * backslash as its content.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function endBreak(array $nodes): ?int
    {
        foreach ($nodes as $node) {
            if ($node instanceof Comment && $this->read->form($node) === 'line') {
                return null;
            }
        }
        for ($at = count($nodes) - 1; $at >= 0; $at--) {
            if (!$nodes[$at] instanceof Text || $nodes[$at]->value !== '') {
                return $nodes[$at] instanceof HardBreak ? $at : null;
            }
        }

        return null;
    }
}
