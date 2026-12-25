<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutWrap;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\PlanSession;
use MarkupCarve\Carve\Writer\ReadbackScope;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Text;
use MarkupCarve\Carve\Writer\WriteSession;

/**
 * A `GroupWriter` over the PHP block writer: the group is written as a document of its own, with the escapes of the
 * state keyed by the paths the group's nodes take there. The paragraphs' places come from the marked write.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedWrite from \MarkupCarve\Carve\Writer\Check\MarkedTrace
 * @internal
 */
final class TreeGroupWriter implements GroupWriter
{
    private WriteSession $writer;

    private bool $injectedWriter;

    /**
     * The entries of the layout by path, made on first use.
     *
     * @var array<string, \MarkupCarve\Carve\Layout\LayoutNode>|null
     */
    private ?array $entries = null;

    /**
     * @var int
     */
    private const GLUE_MEMO_SIZE = 4096;

    /**
     * @var array<string, true> The blocks carve-js writes with `textLeaf`.
     */
    public const TEXT_LEAVES = ['paragraph' => true, 'heading' => true, 'definition_term' => true];

    /**
     * @var array<string, true> The blocks whose content carve-js writes as one run of inlines.
     */
    public const INLINE_LEAVES = self::TEXT_LEAVES + ['snippet_definition' => true, 'cell_paragraph' => true, 'line' => true];

    /**
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout The layout of the whole document; each group takes the entries of its blocks.
     * @param bool $layoutIsGroup Whether the layout paths were already rebased to this group.
     * @param \MarkupCarve\Carve\Writer\WriteSession|null $writer
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    public function __construct(
        private array $options = [],
        private ?Layout $layout = null,
        private bool $layoutIsGroup = false,
        ?WriteSession $writer = null,
        private readonly ?ReadbackScope $scope = null,
    ) {
        $this->writer = $writer ?? new WriteSession();
        $this->injectedWriter = $writer !== null;
    }

    public function hasLayout(): bool
    {
        return $this->layout !== null;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function write(WriterState $w, array $group): void
    {
        if (!$this->injectedWriter && $this->writer->text !== $w->text) {
            $this->writer = new WriteSession($w->text, $w->compare);
        }
        $w->groupCandidate = null;
        $w->groupFragments = null;
        $w->groupBare = null;
        $w->treeGroupState()->loseWritten($group);
        $w->treeGroupState()->escapeBacktickKinds($group);
        (new PendingCarets($w))->keep($group);
        $w->treeGroupState()->placeEscapes($group);
        [$tree, $escapes, $forms] = $this->document($w, $group);
        if ($w->treeGroupState()->escapeLoneLinkBrackets($group, $tree)) {
            [$tree, $escapes, $forms] = $this->document($w, $group);
        }
        // The places of a block read alone are not used, so it needs no marked write.
        $plain = $this->plainGroup($tree, $group) || ($this->isLone($group) && $w->authoredSlots === null);
        $map = [];
        foreach ($group as $at => $node) {
            $map[(int)substr($node->path, strlen('/children/'))] = $at;
        }
        $layout = $this->layoutFor($w, $map, $group);
        $options = $this->groupOptions($w, $group, $forms);
        $places = $layout === null ? null : [$map, $this->roots($group)];
        $key = PlanSession::key([$tree, $escapes, $options, $places, $this->scope], $this->writer->text->nodeKeys);
        $this->writer->text->group->start();
        try {
            $candidate = $plain ? null : $this->writer->rangeCandidate($tree, $layout, $options, $escapes, scope: $this->scope);
            $source = $candidate['source'] ?? $this->bare($w, $tree, $escapes, $map, $layout, $options);
        } finally {
            $glued = $this->writer->text->group->take();
        }
        $w->groupCandidate = $candidate;
        $w->groupFragments = $candidate['fragments'] ?? null;
        $glued = $this->rememberGlue($key, $glued, $options);
        if ($glued !== []) {
            $w->treeGroupState()->glue($group, $glued);
        }
        // A group whose blocks are all lost writes no line, which carve-js leaves out of the document.
        $w->lines = $source === '' ? [] : explode("\n", str_ends_with($source, "\n") ? substr($source, 0, -1) : $source);
        $this->recordParagraphStarts($w, $group);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function recordParagraphStarts(WriterState $w, array $group): void
    {
        $candidate = $w->groupCandidate;
        $w->starts = [];
        if ($candidate === null) {
            $w->starts[] = [$group[0], 0];
            $w->lines = $w->authoredSlots?->withLazyLines($w->lines, ['/children/0' => 0]) ?? $w->lines;

            return;
        }
        $starts = [];
        $paragraphs = [];
        foreach ($group as $at => $node) {
            $this->paragraphs($node, "/children/{$at}", $paragraphs);
        }
        foreach ($candidate['paragraphStarts'] ?? [] as $path => [$line, $column]) {
            $starts[$path] = $line;
            if (isset($paragraphs[$path]) && $column < WriterState::PLACE_COLUMNS) {
                $w->starts[] = [$paragraphs[$path], $line * WriterState::PLACE_COLUMNS + $column];
            }
        }
        $w->lines = $w->authoredSlots?->withLazyLines($w->lines, $starts) ?? $w->lines;
    }

    /**
     * A lone paragraph with no field beside its content starts the source without a marked write.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function plainGroup(AstNode $tree, array $group): bool
    {
        if (count($group) !== 1 || $group[0]->kind !== NodeType::Paragraph) {
            return false;
        }
        $first = (new NodeRead())->childList($tree)[0] ?? null;

        return $first !== null && array_diff(array_keys((new ReadonlyInput())->fields($first)), ['type', 'pos', 'id', 'children']) === [];
    }

    /**
     * The bare write of a lone paragraph group, kept for `marked()` where it took no branch of a group write.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $escapes
     * @param array<int, int> $map
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function bare(WriterState $w, AstNode $tree, array $escapes, array $map, ?Layout $layout, array $options): string
    {
        $state = $this->writer->text->writeState();
        $source = $this->writer->bareSource($tree, $layout, $options, $escapes, $this->scope);
        $flag = $this->writer->repairFlag();
        if ($flag !== null && !$this->writer->text->group->diverged()) {
            $w->groupBare = [$this, $tree, $escapes, $map, $state, $source, $flag];
        }

        return $source;
    }

    /**
     * The marked spelling of a group, requested only when an inline comparison stopped before all parsed constructs.
     *
     * @phpstan-return MarkedWrite
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array{source: string, ...}
     */
    public function marked(WriterState $w, array $group): array
    {
        if ($w->groupCandidate !== null) {
            return $w->groupCandidate;
        }
        [$tree, $escapes, $forms] = $this->document($w, $group);
        $map = [];
        foreach ($group as $at => $node) {
            $map[(int)substr($node->path, strlen('/children/'))] = $at;
        }
        $options = $this->groupOptions($w, $group, $forms);
        $bare = $w->groupBare;
        // document() rebuilds a wrapper around the same immutable block nodes. Its identity changes, while identical
        // children and the checked escape, map and write state keep the prior bare source valid for this trace.
        $known = $bare !== null && $bare[0] === $this && $bare[1] instanceof Document
            && $bare[1]->children === $tree->children
            && $bare[2] === $escapes && $bare[3] === $map
            && $bare[4] === $this->writer->text->writeState() ? [$bare[5], $bare[6]] : null;

        return $this->writer->rangeCandidate($tree, $this->layoutFor($w, $map, $group), $options, $escapes, $known, $this->scope);
    }

    /**
     * The `hardBreakOpener` fact the sidecar records for the div `div` of the group that starts at block `first`, or
     * null for none (C2-L-034, carve-js `usesHardBreakOpener`).
     */
    public function hardBreakOpener(Node $div, int $first): ?bool
    {
        if ($this->layout === null || !$this->layoutIsGroup || preg_match('#^/children/(\d+)(.*)$#', $div->path, $m) !== 1) {
            return null;
        }
        $path = '/children/' . ((int)$m[1] - $first) . $m[2];
        foreach ($this->layout->nodes as $entry) {
            if ($entry->path === $path) {
                return $entry->hardBreakOpener;
            }
        }

        return null;
    }

    /**
     * The path in the group's document of each node that keeps its path: the blocks of the group, or the block inside
     * containers made around it (`LoneBlock`). Null for the blocks that a container of its own path stands without.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<string, string|null>
     */
    private function roots(array $group): array
    {
        $roots = [];
        foreach ($group as $at => $node) {
            $pending = [[$node, "/children/{$at}"]];
            while (($item = array_pop($pending)) !== null) {
                [$node, $path] = $item;
                if ($node->path !== '') {
                    if ($node->emptied) {
                        $roots[$node->path . '/children'] = null;
                    }
                    $roots[$node->path] = $path;

                    continue;
                }
                foreach ($node->children() as $index => $child) {
                    $pending[] = [$child, "{$path}/children/{$index}"];
                }
            }
        }

        return $roots;
    }

    /**
     * Whether a block to read alone is written, in containers made around it or without its blocks.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function isLone(array $group): bool
    {
        return count($group) === 1 && ($group[0]->path === '' || $group[0]->emptied);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param array<int, int> $map
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return \MarkupCarve\Carve\Layout\Layout|null
     */
    private function layoutFor(WriterState $w, array $map, array $group): ?Layout
    {
        if ($this->layout === null || (!$this->layoutIsGroup && !$this->isLone($group))) {
            return $this->layout === null ? null : $this->writer->groupLayout($this->layout, $map);
        }
        if (!$this->isLone($group) && ($map[$w->groupFirst] ?? null) === 0) {
            return $this->layout;
        }
        $roots = [];
        foreach ($this->roots($group) as $from => $to) {
            $roots[$this->layoutPath($from, $w->groupFirst)] = $to;
        }

        return $this->writer->rebasedLayout($this->layout, $this->entriesOf($group, $w->groupFirst), $roots);
    }

    /**
     * The path the layout has for the node at `$path` of the document.
     */
    private function layoutPath(string $path, int $first): string
    {
        if (!$this->layoutIsGroup || preg_match('#^/children/(\d+)(.*)$#', $path, $m) !== 1) {
            return $path;
        }

        return '/children/' . ((int)$m[1] - $first) . $m[2];
    }

    /**
     * The layout entry at `$path` of the document.
     */
    private function entryAt(string $path, int $first): ?LayoutNode
    {
        if ($this->entries === null) {
            $this->entries = [];
            foreach ($this->layout->nodes ?? [] as $entry) {
                $this->entries[$entry->path] = $entry;
            }
        }

        return $this->entries[$this->layoutPath($path, $first)] ?? null;
    }

    /**
     * The layout entries of the nodes of `$group`, so that a block read alone does not walk those of the whole group.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $first
     *
     * @return list<\MarkupCarve\Carve\Layout\LayoutNode>
     */
    private function entriesOf(array $group, int $first): array
    {
        $root = $this->entryAt('', $first);
        $entries = $root === null ? [] : [$root];
        foreach ($this->ownNodes($group) as $node) {
            $entry = $this->entryAt($node->path, $first);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * The nodes of `$group` that have a path in the document, in document order.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return iterable<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function ownNodes(array $group): iterable
    {
        $pending = array_reverse($group);
        while (($node = array_pop($pending)) !== null) {
            if ($node->path !== '') {
                yield $node;
            }
            foreach (array_reverse($node->slotLists()) as $children) {
                array_push($pending, ...array_reverse($children));
            }
        }
    }

    /**
     * The recorded places at which the cell breaks into continuation rows. A record that contradicts the row gives none
     * (C2-L-006), and without the count of the rows the wraps alone place them.
     */
    public function cellWraps(Node $row, Node $cell, int $first): CellWraps
    {
        $wraps = $this->entryAt($cell->path, $first)->wraps ?? [];
        usort($wraps, static fn (LayoutWrap $a, LayoutWrap $b): int => [$a->col ?? 0, $a->line] <=> [$b->col ?? 0, $b->line]);
        $below = $this->entryAt($row->path, $first)->continuationLines ?? PHP_INT_MAX;
        $covers = $cell->field('colspan') ?? 1;
        $base = $this->layoutPath($cell->path, $first);
        $points = [];
        $lines = [];
        $last = [0, 0];
        foreach ($wraps as $wrap) {
            $place = [$wrap->col ?? 0, $wrap->line];
            if (($wrap->row ?? 0) !== 0 || $place[0] >= $covers || $wrap->line < 1 || $wrap->line > $below || $place <= $last) {
                return new CellWraps();
            }
            $path = $cell->path . substr($wrap->path, strlen($base));
            $points[$path][] = $wrap->offset;
            $lines[] = $wrap->line;
            $last = $place;
        }

        return new CellWraps($points, $lines);
    }

    /**
     * The offsets of the braced openers `{*`, `{/`, `{-`, `{=` of `value` that no closer of the same mark ends.
     *
     * @return list<int>
     */
    public static function unclosedBraces(string $value): array
    {
        $open = [];
        $length = strlen($value);
        for ($at = 0; $at + 1 < $length; $at++) {
            if ($value[$at] === Atom::ESCAPE && Compare::isAsciiPunctuation($value[$at + 1])) {
                $at++;

                continue;
            }
            if ($value[$at] === Marks::LBRACE && str_contains(Position::UNCLOSED_MARKS, $value[$at + 1])) {
                $open[] = [$value[$at + 1], $at];
            } elseif ($value[$at + 1] === Marks::RBRACE && $open !== [] && $open[count($open) - 1][0] === $value[$at]) {
                array_pop($open);
            }
        }

        return array_map(static fn (array $entry): int => $entry[1], $open);
    }

    /**
     * Whether the text `after` starts with `mark` or a word character, which braces the pair before it.
     */
    public static function bracedBy(?Node $after, string $mark): bool
    {
        if ($after?->kind !== NodeType::Text || ($after->value ?? '') === '') {
            return false;
        }

        return str_starts_with($after->value ?? '', $mark) || Chars::isWord(Chars::at($after->value ?? '', 0));
    }

    /**
     * The pairs a write braced for its neighbors. A write the memo of `Writer` answers runs no inline writer, so the
     * pairs of the first such write are kept with the same inputs.
     *
     * @param string $key
     * @param array<string, true> $glued
     * @param array<string, mixed> $options
     *
     * @return array<string, true>
     */
    private function rememberGlue(string $key, array $glued, array $options): array
    {
        if ($this->writer->compare->glueMemo === null) {
            return $glued;
        }
        if (isset($this->writer->compare->glueMemo[$key])) {
            return $glued === [] ? $this->writer->compare->glueMemo[$key][0] : $glued;
        }
        if (count($this->writer->compare->glueMemo) >= self::GLUE_MEMO_SIZE) {
            $this->writer->compare->glueMemo = [];
        }
        $this->writer->compare->glueMemo[$key] = [$glued, $options];

        return $glued;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function pairEscapes(WriterState $w, array $group): array
    {
        [$tree, $escapes] = $this->document($w, $group, false);
        $pairs = Text::treePairOpeners($tree, $escapes, $w->groupFragments);
        if ($pairs === []) {
            return [];
        }
        $texts = [];
        foreach ($group as $at => $node) {
            self::noteTexts($node, "/children/{$at}", $texts);
        }
        $found = [];
        foreach ($pairs as $path => $offsets) {
            $text = $texts[$path] ?? null;
            if ($text === null) {
                continue;
            }
            foreach (array_keys($offsets) as $offset) {
                if (!isset($escapes[$path][$offset])) {
                    $found[] = new Escape($text, $offset);
                }
            }
        }

        return $found;
    }

    /**
     * Map only punctuation written by bareText. In particular a span closer before attributes has no text entry.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     * @param array<int, true> $places Group byte offsets.
     * @param string|null $visible The lint projection when independent findings can be batched.
     * @param bool $tagRuns Whether only runs of tags may be batched.
     * @param bool $expanded Set to whether the batch added places.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function textEscapes(
        WriterState $w,
        array $group,
        string $source,
        array $places,
        ?string $visible,
        bool $tagRuns = false,
        bool &$expanded = false,
    ): array {
        [$tree, $escapes, $forms] = $this->document($w, $group);
        $lint = new TextLintEscapes();
        $texts = [];
        $map = [];
        foreach ($group as $at => $node) {
            self::noteTexts($node, "/children/{$at}", $texts, $lint);
            $map[$w->groupFirst + $at] = $at;
        }
        $layout = $this->layoutFor($w, $map, $group);
        $options = $this->groupOptions($w, $group, $forms);
        $trace = $this->writer->markedCandidate($tree, $layout, $options, $escapes, $source, $this->scope);
        if ($visible !== null) {
            $count = count($places);
            $places = $lint->consecutive($visible, $trace['text'], $places, $trace['paths'], $source, $tagRuns);
            $expanded = count($places) > $count;
        }
        $asked = [];
        foreach ($places as $at => $_) {
            $code = $trace['text'][$at] ?? null;
            if ($code === null) {
                continue;
            }
            $path = $trace['paths'][$code >> 32];
            $offset = $code & 0xFFFFFFFF;
            $text = $texts[$path] ?? null;
            if ($text !== null && !isset($escapes[$path][$offset]) && ($text->value[$offset] ?? null) === $source[$at]) {
                $asked[] = new Escape($text, $offset);
            }
        }

        return $asked;
    }

    /**
     * The group as a document of its own, with the escapes of `w` by the paths its text nodes take there.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $collectForms
     *
     * @throws \LogicException For a group node that is no read-back view.
     *
     * @return array{\MarkupCarve\Carve\Ast\Node\Document, array<string, array<int, true>>, array<string, bool>}
     */
    private function document(WriterState $w, array $group, bool $collectForms = true): array
    {
        $roots = $this->roots($group);
        $children = [];
        $forms = [];
        foreach ($group as $at => $node) {
            $child = $node->readonly();
            if (!$child instanceof BlockContent) {
                throw new LogicException('A group block has no readonly node: ' . $node->path);
            }
            $children[] = $child;
            if ($collectForms) {
                $w->treeGroupState()->markReadonlyForms($node, "/children/{$at}", [], $forms);
            }
        }
        $escapes = [];
        foreach ($this->isLone($group) ? $this->ownNodes($group) : $w->escaped as $node) {
            $offsets = $w->escapesOf($node);
            $path = $offsets === [] ? null : self::rebased($node->path, $roots);
            foreach ($path === null ? [] : $offsets as $offset) {
                $escapes[$path][$offset] = true;
            }
        }

        return [new Document($children, '3.0'), $escapes, $forms];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Writer\Check\Node> $texts
     * @param \MarkupCarve\Carve\Writer\Check\TextLintEscapes|null $lint
     */
    public static function noteTexts(Node $node, string $path, array &$texts, ?TextLintEscapes $lint = null): void
    {
        if ($node->kind === NodeType::Paragraph) {
            $lint?->paragraph($path);
        }
        if (
            $lint !== null && $node->kind === NodeType::Link
            && in_array($node->string('refForm'), [RefForm::Collapsed->value, RefForm::Shortcut->value], true)
        ) {
            $lint->reference($path);
        } elseif ($node->kind === NodeType::Link) {
            $lint?->independentLabel($path);
        }
        if ($node->kind === NodeType::Text) {
            $texts[$path] = $node;
        }
        foreach ($node->slotLists() as $name => $list) {
            foreach ($list as $at => $child) {
                $own = $child->path === "{$node->path}/{$name}" ? "{$path}/{$name}" : "{$path}/{$name}/{$at}";
                self::noteTexts($child, $own, $texts, $lint);
            }
        }
    }

    /**
     * @param string|null $path
     * @param array<string, string> $roots
     */

    /**
     * The write options of the group: the forms the comparison decided and the links case eight leaves bare (C2-W-125).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<string, bool> $forms
     *
     * @return array<string, mixed>
     */
    private function groupOptions(WriterState $w, array $group, array $forms): array
    {
        // C2-W-005: a group write starts on its own first line; the passes decide the blank line (`blankFirst`).
        $options = [...$this->options, '__group' => true];
        // Child zero in a temporary group is not necessarily child zero in the document (C2-W-052).
        if ($group[0]->path !== '/children/0') {
            $options['__laterGroup'] = true;
        }
        if ($w->authoredSlots !== null) {
            $options['__authoredSlots'] = $w->authoredSlots;
        }
        if ($forms !== []) {
            $options['__checkForms'] = $forms;
        }
        if ($w->caseEightLinks === []) {
            return $options;
        }
        $roots = $this->roots($group);
        $links = [];
        foreach ($w->caseEightLinks as $link) {
            $path = self::rebased($link->path, $roots);
            if ($path !== null) {
                $links[] = $path;
            }
        }

        return $links === [] ? $options : [...$options, '__caseEight' => $links];
    }

    /**
     * @param string|null $path
     * @param array<string, string|null> $roots
     */
    public static function rebased(?string $path, array $roots): ?string
    {
        if ($path === null) {
            return null;
        }
        foreach ($roots as $from => $to) {
            if ($path === $from || str_starts_with($path, $from . '/')) {
                return $to === null ? null : $to . substr($path, strlen($from));
            }
        }

        return null;
    }

    /**
     * The outermost paragraphs at and below `$node`, by path.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Writer\Check\Node> $paragraphs
     */
    private function paragraphs(Node $node, string $path, array &$paragraphs): void
    {
        if ($node->kind === NodeType::Paragraph) {
            $paragraphs[$path] = $node;

            return;
        }
        foreach ($node->slotLists() as $name => $list) {
            foreach ($list as $at => $child) {
                $own = $child->path === "{$node->path}/{$name}" ? "{$path}/{$name}" : "{$path}/{$name}/{$at}";
                $this->paragraphs($child, $own, $paragraphs);
            }
        }
    }
}
