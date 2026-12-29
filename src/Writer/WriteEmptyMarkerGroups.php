<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\TextLintEscapes;

/**
 * C2-W-016, C2-W-124: a marker that loses its only text to the line ending reads back as text, and its list as a shorter
 * one or as a paragraph. No spelling of such a group compares equal, so the group passes escape and report items whose
 * content still reads back. The local write names exactly the lost text.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteEmptyMarkerGroups
{
    /**
     * @var array<int, array{int, int}> The byte range of each group the last `passesRepair()` wrote, by its first block.
     */
    private array $repairedSpans = [];

    /**
     * The groups with such a marker and a text at each marker. Null where there is none. A group that loses more than its
     * markers and the CRs at its line ends is left out.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     */
    private function emptyMarkers(Node $tree, ?Layout $layout, array $options, WriteResult $local): ?EmptyMarkers
    {
        [$source, $ranges] = $this->localRanges ?? ['', null];
        $groups = $source === $local->source ? $this->emptyMarkerGroups($tree, $local, $ranges ?? []) : [];
        $text = $groups === [] ? null : $this->unusedText($source);
        if ($text === null) {
            return null;
        }
        $content = new MarkerContent($this->nodeRead, $text);
        $marked = $this->withMarkerTexts($tree, $local, $groups, $text);
        $kept = $this->localRanges;
        [$written, $records] = $this->recording(fn (): WriteResult => $this->localWrite($marked, $layout, $options, false)[0], false);
        $this->localRanges = $kept;
        $spans = $this->spansOf($records[0][1] ?? []);
        $read = $content->blocksIn($this->compare->read($written->source, $options), array_intersect_key($spans, $groups));
        $trimmed = array_values($this->nodeRead->childList($this->trimmedTree($marked, $layout, $options)));
        $blocks = array_values($this->nodeRead->childList($marked));
        $found = [];
        foreach ($groups as $first => $last) {
            $wanted = array_slice($trimmed, $first, $last - $first + 1);
            if ($this->blocksPrint($tree, $wanted) === $this->blocksPrint($tree, $read[$first] ?? [])) {
                $found[$first] = array_slice($blocks, $first, $last - $first + 1);
            }
        }

        return $found === [] ? null : new EmptyMarkers($found, $content);
    }

    /**
     * A private-use character that `$source` does not hold, null where it holds each of them.
     */
    private function unusedText(string $source): ?string
    {
        preg_match_all('/[\x{E000}-\x{F8FF}]/u', $source, $found);
        $used = array_fill_keys($found[0], true);
        for ($code = 0xE000; $code <= 0xF8FF; $code++) {
            $text = mb_chr($code, 'UTF-8');
            if (!isset($used[$text])) {
                return $text;
            }
        }

        return null;
    }

    /**
     * `passesRepair()` of a tree that loses CRs at line ends. A group of `emptyMarkers()` keeps its range in the local
     * write, or else the form of its rounds, where that holds the rest of its content. The local write reports its losses.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Ast\Node $trimmed The tree without the blanks at its line ends.
     * @param array{\MarkupCarve\Carve\Layout\Layout|null, \MarkupCarve\Carve\Layout\Layout|null} $layouts The layouts of both.
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     * @param array<string, array<int>> $removed
     */
    private function lineEndRepair(
        Node $tree,
        Node $trimmed,
        array $layouts,
        array $options,
        WriteResult $local,
        array $removed,
    ): ?WriteResult {
        $markers = $this->emptyMarkers($tree, $layouts[0], $options, $local);
        $ranges = $this->localRanges[1] ?? null;
        $form = null;
        $held = [];
        if ($markers !== null && $ranges !== null) {
            $held = $markers->held($this->compare->read($local->source, $options), $this->spansOf($ranges));
            $form = $held === [] ? null : [$local->source, $ranges, array_fill_keys(array_keys($held), true)];
        }
        $losses = [];
        [$candidate, , $refused] = $this->passesRepair($trimmed, $layouts[1], $options, $losses, form: $form, recoverGroups: true);
        if ($refused) {
            return null;
        }
        $diagnostics = $this->lossDiagnostics($losses, $removed);
        if ($markers !== null) {
            $rest = array_diff_key($markers->groups, $held);
            if ($rest !== []) {
                $spans = array_intersect_key($this->repairedSpans, $rest);
                $held += $markers->held($this->compare->read($candidate, $options), $spans);
            }
            $diagnostics = $this->heldLosses($tree, $diagnostics, $markers, $held);
        }

        return new WriteResult($candidate, $diagnostics);
    }

    /**
     * The losses outside the held groups, and the tasks that became text in them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param \MarkupCarve\Carve\Writer\EmptyMarkers $markers
     * @param array<int, list<int>> $held
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function heldLosses(Node $tree, array $diagnostics, EmptyMarkers $markers, array $held): array
    {
        $blocks = [];
        $children = array_values($this->nodeRead->childList($tree));
        $tasks = [];
        foreach ($held as $first => $lost) {
            $paths = [];
            foreach (array_keys($markers->groups[$first]) as $at) {
                $blocks[$first + $at] = true;
                if ($lost !== []) {
                    array_push($paths, ...$this->taskPaths($children[$first + $at], '/children/' . ($first + $at)));
                }
            }
            array_push($tasks, ...array_intersect_key($paths, array_flip($lost)));
        }
        $kept = array_filter($diagnostics, fn (Diagnostic $entry): bool => !isset($blocks[$this->blockOf((string)$entry->path)]));

        return [...array_values($kept), ...array_map($this->lostTask(...), $tasks)];
    }

    private function lostTask(string $path): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('field-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell the task field of a list_item node here',
            $path . '/task',
        );
    }

    /**
     * The paths of the items with a task, in the order of `NodeRead::withEachNode()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value A node, or a list or map that holds nodes at any depth.
     * @param string $path
     *
     * @return list<string>
     */
    private function taskPaths(Node|array $value, string $path): array
    {
        $paths = $value instanceof ListItem && $value->task !== null ? [$path] : [];
        $held = $value instanceof Node
            ? [...$this->nodeRead->fieldValues($value), 'slots' => $this->nodeRead->slots($value)] : $value;
        foreach ($held as $name => $child) {
            if ($child instanceof Node || is_array($child)) {
                array_push($paths, ...$this->taskPaths($child, $path . '/' . $name));
            }
        }

        return $paths;
    }

    /**
     * Whether a block with such a marker holds a task beside it, which the loss of its list turns into text.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<int, true> $blocks
     */
    private function holdsTask(Node $tree, array $blocks): bool
    {
        foreach (array_intersect_key(array_values($this->nodeRead->childList($tree)), $blocks) as $at => $block) {
            foreach ($this->taskPaths($block, '/children/' . $at) as $path) {
                if ($this->emptyMarkerOwner($tree, $path . '/children/0/children/0') === null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * C2-W-146: the escapes that lint asks for in the read-back of a list with such a marker. The lint round writes the
     * tree of that read-back, whose marker lines differ from these, so it cannot place them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\Check\TextLintEscapes $lint
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     */
    private function markerLintEscapes(Node $tree, array $options, TextLintEscapes $lint, WriteResult $written): WriteResult
    {
        if ($this->markedLosses($tree, $written) === []) {
            return $written;
        }
        $read = $this->compare->read($written->source, $options);
        $places = [];
        foreach ($lint->findings($written->source, $read, null) as $finding) {
            $at = $finding->range->startOffset ?? null;
            if ($at !== null && ctype_punct($written->source[$at] ?? '')) {
                $places[$at] = true;
            }
        }
        ksort($places);
        $source = '';
        $from = 0;
        foreach (array_keys($places) as $at) {
            $source .= substr($written->source, $from, $at - $from) . '\\';
            $from = $at;
        }
        $source .= substr($written->source, $from);

        return $places !== [] && $this->readsBack($source, $this->compare->print($read), $options)
            ? new WriteResult($source, $written->diagnostics) : $written;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     *
     * @return array<int, true> The top-level blocks with such a marker.
     */
    private function markedLosses(Node $tree, WriteResult $local): array
    {
        $marked = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (str_ends_with($path, '/value') && $this->emptyMarkerOwner($tree, substr($path, 0, -6)) !== null) {
                $marked[$this->blockOf($path)] = true;
            }
        }

        return $marked;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     * @param array<int, GroupRange> $ranges
     *
     * @return array<int, int> The last block of each group with such a marker, by its first.
     */
    private function emptyMarkerGroups(Node $tree, WriteResult $local, array $ranges): array
    {
        $marked = $this->markedLosses($tree, $local);
        $groups = [];
        foreach ($marked === [] ? [] : $ranges as [$first, $last]) {
            if (array_intersect_key(array_fill($first, $last - $first + 1, true), $marked) !== []) {
                $groups[$first] = $last;
            }
        }

        return $groups;
    }

    /**
     * The tree whose lost texts in `$groups` have a spelling: a marker holds `$text`, and any other text ends before its CR.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     * @param array<int, int> $groups
     * @param string $text
     */
    private function withMarkerTexts(Node $tree, WriteResult $local, array $groups, string $text): Node
    {
        $blocks = [];
        foreach ($groups as $first => $last) {
            $blocks += array_fill($first, $last - $first + 1, true);
        }
        $changed = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            $node = isset($blocks[$this->blockOf($path)]) && $this->losesCr($tree, $path)
                ? $this->nodeAt($tree, substr($path, 0, -6)) : null;
            if ($node instanceof Text) {
                $isMarker = $this->emptyMarkerOwner($tree, substr($path, 0, -6)) !== null;
                $changed[spl_object_id($node)] = $isMarker ? $text : rtrim(substr($node->value, 0, -1), " \t");
            }
        }
        $each = function (Node $node) use (&$each, $changed): ?Node {
            $value = $changed[spl_object_id($node)] ?? null;
            if ($value !== null) {
                return $this->nodeRead->withValue($node, $value);
            }
            // A CR behind an inline is a text of its own, which no source spells without the CR.
            $children = $this->nodeRead->childList($node);
            $spelled = array_filter($children, static fn (Node $child): bool => ($changed[spl_object_id($child)] ?? null) !== '');
            $isShorter = count($spelled) < count($children);
            $copy = $isShorter ? $this->nodeRead->withChildren($node, array_values($spelled)) : $node;

            return $this->nodeRead->withEachNode($copy, $each) ?? ($isShorter ? $copy : null);
        };

        return $this->nodeRead->withEachNode($tree, $each) ?? $tree;
    }

    /**
     * The index of the top-level block that `$path` is in, -1 for the document.
     */
    private function blockOf(string $path): int
    {
        return (int)(explode('/', $path, 4)[2] ?? -1);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param list<\MarkupCarve\Carve\Ast\Node> $blocks
     */
    private function blocksPrint(Node $tree, array $blocks): string
    {
        return $this->compare->fingerprint($this->nodeRead->withChildren($tree, $blocks));
    }

    /**
     * @param array<int, GroupRange> $ranges
     *
     * @return array<int, array{int, int}> The byte range of each group by its first block.
     */
    private function spansOf(array $ranges): array
    {
        $spans = [];
        foreach ($ranges as [$first, , $start, $end]) {
            $spans[$first] = [$start, $end];
        }

        return $spans;
    }
}
