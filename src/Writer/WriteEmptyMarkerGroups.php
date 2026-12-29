<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Layout\Layout;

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
     * @var string Stands in for the lost text of a marker in a trial write.
     */
    private const MARKER_TEXT = "\u{E000}";

    /**
     * @var string The markers of lost lists on one line, a task box included.
     */
    private const MARKER_RUN = '/^(?:(?:[-*+]|::?|\(?[0-9A-Za-z]+[.)])(?:[ \t]+\[.\])?(?:[ \t]+|$))+$/uD';

    /**
     * @var array<string, true> The kinds that the text of a lost marker can add or take away.
     */
    private const MARKER_KINDS = [
        'document' => true,
        'list' => true,
        'list_item' => true,
        'definition_list' => true,
        'definition_term' => true,
        'definition_description' => true,
        'paragraph' => true,
        'text' => true,
        'soft_break' => true,
    ];

    /**
     * The blocks of the groups with such a marker, and the tree with a text at each marker. Null where there is none, or
     * where a group loses more than its markers and the CRs at its line ends.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     *
     * @return array{array<int, true>, \MarkupCarve\Carve\Ast\Node}|null
     */
    private function emptyMarkers(Node $tree, ?Layout $layout, array $options, WriteResult $local): ?array
    {
        [$source, $ranges] = $this->localRanges ?? ['', null];
        $blocks = $source === $local->source ? $this->emptyMarkerBlocks($tree, $local, $ranges ?? []) : [];
        $marked = $blocks === [] ? null : $this->withMarkerTexts($tree, $local, $blocks);
        if ($marked === null) {
            return null;
        }
        $kept = $this->localRanges;
        $written = $this->localWrite($marked, $layout, $options, false)[0]->source;
        $this->localRanges = $kept;
        $read = $this->compare->unpositioned($written, $options);
        $same = $this->blocksPrint($this->trimmedTree($marked, $layout, $options), $blocks) === $this->blocksPrint($read, $blocks);

        return $same ? [$blocks, $marked] : null;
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
        if ($markers !== null && $ranges !== null && $this->holdsContentOf($markers[1], $local->source, $options)) {
            $form = [$local->source, $ranges, $markers[0]];
        }
        $losses = [];
        [$candidate, , $refused] = $this->passesRepair($trimmed, $layouts[1], $options, $losses, form: $form, recoverGroups: true);
        if ($refused) {
            return null;
        }
        $diagnostics = $this->lossDiagnostics($losses, $removed);
        if ($markers !== null && $form === null && $this->holdsContentOf($markers[1], $candidate, $options)) {
            $diagnostics = array_values(array_filter(
                $diagnostics,
                fn (Diagnostic $entry): bool => !isset($markers[0][$this->blockOf((string)$entry->path)]),
            ));
        }

        return new WriteResult($candidate, $diagnostics);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     * @param array<int, GroupRange> $ranges
     *
     * @return array<int, true> The blocks of each group with such a marker.
     */
    private function emptyMarkerBlocks(Node $tree, WriteResult $local, array $ranges): array
    {
        $marked = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (str_ends_with($path, '/value') && $this->emptyMarkerOwner($tree, substr($path, 0, -6)) !== null) {
                $marked[$this->blockOf($path)] = true;
            }
        }
        $blocks = [];
        foreach ($marked === [] ? [] : $ranges as [$first, $last]) {
            $group = array_fill_keys(range($first, $last), true);
            if (array_intersect_key($group, $marked) !== []) {
                $blocks += $group;
            }
        }

        return $blocks;
    }

    /**
     * The tree whose lost texts in `$blocks` have a spelling: a marker holds `MARKER_TEXT`, and any other text ends
     * before its CR. Null where a loss of the blocks is another one.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     * @param array<int, true> $blocks
     */
    private function withMarkerTexts(Node $tree, WriteResult $local, array $blocks): ?Node
    {
        $changed = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (!isset($blocks[$this->blockOf($path)])) {
                continue;
            }
            $node = $this->losesCr($tree, $path) ? $this->nodeAt($tree, substr($path, 0, -6)) : null;
            if (!$node instanceof Text) {
                return null;
            }
            $isMarker = $this->emptyMarkerOwner($tree, substr($path, 0, -6)) !== null;
            $changed[spl_object_id($node)] = $isMarker ? self::MARKER_TEXT : rtrim(substr($node->value, 0, -1), " \t");
        }
        $each = function (Node $node) use (&$each, $changed): ?Node {
            $value = $changed[spl_object_id($node)] ?? null;

            return $value === null ? $this->nodeRead->withEachNode($node, $each) : $this->nodeRead->withValue($node, $value);
        };

        return $this->nodeRead->withEachNode($tree, $each);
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
     * @param array<int, true> $blocks
     */
    private function blocksPrint(Node $tree, array $blocks): string
    {
        $children = array_values($this->nodeRead->childList($tree));

        return $this->compare->fingerprint($this->nodeRead->withChildren($tree, array_values(array_intersect_key($children, $blocks))));
    }

    /**
     * Whether `$source` reads back with the content of `$marked`: the same nodes, fields and texts in the same order, but
     * for the lists and breaks around them and for the markers, which are text where a list is lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node $marked
     * @param string $source
     * @param array<string, DecodedValue> $options
     */
    private function holdsContentOf(Node $marked, string $source, array $options): bool
    {
        $wanted = $this->markerContent($marked);
        $at = 0;
        foreach ($this->markerContent($this->compare->unpositioned($source, $options)) as $token) {
            $next = $wanted[$at] ?? null;
            if ($token === $next) {
                $at++;

                continue;
            }
            if ($token[0] !== 'text') {
                return false;
            }
            $ends = $next !== null && $next[0] === 'text' && str_ends_with($token[1], $next[1]);
            if (preg_match(self::MARKER_RUN, $ends ? substr($token[1], 0, -strlen($next[1])) : $token[1]) !== 1) {
                return false;
            }
            $at += $ends ? 1 : 0;
        }

        return $at === count($wanted);
    }

    /**
     * The texts of a tree without the CRs at their ends, and the start with the fields and the end of each other node.
     * The kinds of `MARKER_KINDS` count only where they hold attributes, a language or a direction.
     *
     * @return list<array{string, string}>
     */
    private function markerContent(Node $tree): array
    {
        $input = new ReadonlyInput(kinds: false, positions: false, nodeIds: false);
        $tokens = [];
        $each = function (Node $node) use (&$each, &$tokens, $input): ?Node {
            $kind = $node->type()->value;
            $fields = $input->fields($node);
            if (isset(self::MARKER_KINDS[$kind])) {
                $value = $node instanceof Text ? rtrim($node->value, "\r") : '';
                if ($value !== '' && $value !== self::MARKER_TEXT) {
                    $tokens[] = ['text', $value];
                }
                $fields = array_intersect_key($fields, ['attrs' => true, 'lang' => true, 'dir' => true]);
                if ($fields === []) {
                    $this->nodeRead->withEachNode($node, $each);

                    return null;
                }
            }
            unset($fields['children']);
            ksort($fields);
            $tokens[] = ['node ' . $kind, serialize($fields)];
            $this->nodeRead->withEachNode($node, $each);
            $tokens[] = ['end ' . $kind, ''];

            return null;
        };
        $each($tree);

        return $tokens;
    }
}
