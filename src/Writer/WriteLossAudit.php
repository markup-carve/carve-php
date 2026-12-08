<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\DocumentData;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Options;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteLossAudit
{
    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param string $joined
     * @param string $source
     *
     * @return void
     */
    private function record(State $w, string $joined, string $source): void
    {
        if ($this->captured !== null) {
            $this->captured[] = [$source, $this->groupRanges($w, $joined, $source)];
        }
    }

    /**
     * The byte range of each top-level block group in `$source`, null where the source is no prefix of blank lines
     * in front of the joined lines.
     *
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param string $joined
     * @param string $source
     *
     * @return array<int, array{int, int, int, int, bool}>|null
     */
    private function groupRanges(State $w, string $joined, string $source): ?array
    {
        $shift = strlen($source) - strlen($joined);
        if ($shift < 0 || !str_ends_with($source, $joined) || trim(substr($source, 0, $shift), "\n") !== '') {
            return null;
        }
        $offsets = [];
        $at = $shift;
        foreach ($w->lines as $i => $line) {
            $offsets[$i] = $at;
            $at += strlen($line) + 1;
        }
        $offsets[count($w->lines)] = $at;
        $ranges = [];
        foreach ($w->rootGroups as [$first, $last, $start, $end, $undecided]) {
            $end = min($end, count($w->lines));
            if ($start >= $end) {
                return null;
            }
            $ranges[] = [$first, $last, $offsets[$start], $offsets[$end] - 1, $undecided];
        }

        return $ranges;
    }

    /**
     * C2-X-026: the canonical spelling of a list of blocks as a document body, final line feed included, `''` when
     * empty. The blocks are decoded AST JSON; their losses are in the diagnostic form.
     *
     * @param array<mixed> $blocks
     * @param array<string, mixed> $options
     *
     * @return string
     */
    public function writeBlocks(array $blocks, array $options = []): string
    {
        return $this->writeBlocksWithDiagnostics($blocks, $options)->source;
    }

    /**
     * @param array<mixed> $blocks
     * @param array<string, mixed> $options
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public function writeBlocksWithDiagnostics(array $blocks, array $options = []): WriteResult
    {
        $document = [
            'type' => NodeType::Document,
            'astVersion' => AstVersion::CURRENT,
            'children' => (new Kinds())->blocks(array_values($blocks)),
        ];

        $result = $this->writeWithDiagnostics($document, null, $options);

        return $blocks === [] ? new WriteResult('', $result->diagnostics) : $result;
    }

    /**
     * The sidecar entries by path (C2-L-010).
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return array<string, \MarkupCarve\Carve\Layout\LayoutNode>
     */
    private function facts(?Layout $layout): array
    {
        $facts = [];
        foreach ($layout === null ? [] : $layout->nodes as $entry) {
            if (
                $entry->bare !== null || $entry->continuationLines !== null || $entry->fenced !== null
                || $entry->hardBreakOpener !== null || $entry->headerRows !== null || $entry->sourceFormat !== null
                || $entry->wraps !== null || $entry->rawRef !== null || $entry->optionSpelling !== null
            ) {
                $facts[$entry->path] = $entry;
            }
        }

        return $facts;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, true>
     */
    private function linkKeys(array $options): array
    {
        $keys = [];
        if (is_array($options['linkKeys'] ?? null)) {
            foreach ($options['linkKeys'] as $key => $_) {
                if (is_string($key)) {
                    $keys[$key] = true;
                }
            }
        }

        return $keys;
    }

    /**
     * C2-W-134: the entries a call that returns only source throws on.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function refusing(array $diagnostics): array
    {
        return array_values(array_filter(
            $diagnostics,
            fn (Diagnostic $d): bool => isset(self::REFUSING_CODES[$d->code]),
        ));
    }

    /**
     * C2-W-134: the source alone; a loss throws.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Writer\CarveWriteError
     *
     * @return string
     */
    public function write(Node|array $tree, ?Layout $layout = null, array $options = []): string
    {
        $result = $this->writeWithDiagnostics($tree, $layout, $options);
        $refused = $this->refusing($result->diagnostics);
        if ($refused !== []) {
            throw new CarveWriteError($refused);
        }

        return $result->source;
    }

    /**
     * `carve fmt`: parse with the sidecar, then write (C2-W-001, C2-W-087).
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout A record to use in place of the one this parse gives.
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public function formatWithDiagnostics(string $source, array $options = [], ?Layout $layout = null): WriteResult
    {
        Options::from($options, ['format']);
        $parsed = $this->compare->readWithLayout($source, $options);
        HeapPages::release();
        // C2-W-103: formatting keeps parse findings even when the canonical source closes an open construct.
        $parseDiagnostics = array_values(array_filter(
            $parsed->diagnostics,
            fn (Diagnostic $entry): bool => $entry->code !== 'include-no-resolver',
        ));
        $tree = (new SharedDocument())->document($parsed->tree);
        $parseDiagnostics = EntryOrder::sort($tree, $parseDiagnostics);
        $writeLayout = $layout ?? $parsed->layout;
        $tickPaths = str_contains($source, '\\`') ? $this->wrappedHeadingLinkTickPaths($tree) : [];
        // The read-back parser may need the same memory as the initial parse.
        // Release its object tree before the writer begins that repair work.
        unset($parsed);
        // A parsed document of independent repeated groups can use their checked forms before the full writer's
        // reference and repair setup. Its join is read back when it differs from the parsed source.
        $repeated = $this->canonicalRepeatedGroups($tree, $writeLayout, $options, $source);
        if ($repeated !== null) {
            return new WriteResult($repeated->source, $parseDiagnostics);
        }
        $this->parsedSource = $source;
        try {
            $written = $this->writeWithDiagnostics($tree, $writeLayout, $options);
            $written = $this->withWrappedLinkTicks($written, $source, $tree, $writeLayout, $options, $tickPaths);

            return new WriteResult($written->source, [...$parseDiagnostics, ...$written->diagnostics]);
        } finally {
            $this->parsedSource = null;
        }
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @throws \MarkupCarve\Carve\Writer\CarveWriteError
     *
     * @return string
     */
    public function format(string $source, array $options = [], ?Layout $layout = null): string
    {
        $result = $this->formatWithDiagnostics($source, $options, $layout);
        $refused = $this->refusing($result->diagnostics);
        if ($refused !== []) {
            throw new CarveWriteError($refused);
        }

        return $result->source;
    }

    /**
     * @param array<mixed> $nodes
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private function collect(array $nodes, State $w): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                if ($node instanceof AbbreviationDef) {
                    $w->abbreviations[$node->key] ??= $node->expansion;
                } elseif ($node instanceof LinkReferenceDefinition) {
                    $w->labels[$node->key] = true;
                }
                $children = $node->children ?? null;
                if (is_array($children)) {
                    $this->collect($children, $w);
                }

                continue;
            }
            if (!is_array($node)) {
                continue;
            }
            $type = $this->nodeRead->kind($node);
            $key = $type === NodeType::AbbreviationDef || $type === NodeType::LinkReferenceDefinition
                ? $this->nodeRead->string($node, 'key') : null;
            if ($key !== null && $type === NodeType::AbbreviationDef) {
                $w->abbreviations[$key] ??= $this->nodeRead->str($node, 'expansion');
            } elseif ($key !== null) {
                $w->labels[$key] = true;
            }
            $children = $this->nodeRead->children($node);
            if ($children !== null) {
                $this->collect($children, $w);
            }
        }
    }

    /**
     * C2-M-074, C2-W-117: reports each field of `UNSPELLED_FIELDS` and each `dir` a node carries, at any depth. An
     * array without a `type` is a container (a list, `slots`), walked as `TreeDepth` walks it.
     *
     * @param array<mixed> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private function fieldLosses(array $nodes, string $path, State $w): void
    {
        foreach ($nodes as $at => $node) {
            if (!$node instanceof Node && !is_array($node)) {
                continue;
            }
            $here = $path . '/' . $at;
            if ($node instanceof Node) {
                $this->nodeFieldLosses($node, $here, $w);

                continue;
            }
            $type = $this->nodeRead->kind($node);
            if ($type === null) {
                if (is_array($node)) {
                    $this->fieldLosses($node, $here, $w);
                }

                continue;
            }
            foreach (self::UNSPELLED_FIELDS[$type->value] ?? [] as $field) {
                if ($this->nodeRead->has($node, $field)) {
                    $w->lose($here, $type->value, $field);
                }
            }
            // C2-W-117: an atom that hosts no attribute block reports one of its fields (`Inline::loseAtomAttributes()`).
            $hostsDir = isset(Inline::NO_HOSTS[$type->value])
                && ($this->nodeRead->has($node, 'attrs') || $this->nodeRead->has($node, 'lang'));
            if ($this->nodeRead->has($node, 'dir') && !$hostsDir) {
                $w->lose($here, $type->value, 'dir');
            }
            foreach ($node instanceof Node ? (array)$node : $node as $field => $value) {
                if ($value instanceof NodeSlots) {
                    $value = $value->items;
                }
                if (($value instanceof Node || is_array($value)) && !isset(self::UNWALKED_FIELDS[$field])) {
                    $this->fieldLosses([$field => $value], $here, $w);
                }
            }
        }
    }

    /**
     * `fieldLosses()` of one readonly node at `$here`.
     */
    private function nodeFieldLosses(Node $node, string $here, State $w): void
    {
        $type = $this->nodeRead->kind($node);
        foreach (self::UNSPELLED_FIELDS[$type->value] ?? [] as $field) {
            if (isset($node->{$field})) {
                $w->lose($here, $type->value, $field);
            }
        }
        $hostsDir = isset(Inline::NO_HOSTS[$type->value]) && (isset($node->attrs) || isset($node->lang));
        if (isset($node->dir) && !$hostsDir) {
            $w->lose($here, $type->value, 'dir');
        }
        foreach ($this->nodeRead->walkFields($node) as $field) {
            if (isset(self::UNWALKED_FIELDS[$field])) {
                continue;
            }
            $value = $node->{$field};
            if ($value instanceof NodeSlots) {
                $value = $value->items;
            }
            if ($value instanceof Node) {
                $this->nodeFieldLosses($value, $here . '/' . $field, $w);
            } elseif (is_array($value)) {
                $this->fieldLosses($value, $here . '/' . $field, $w);
            }
        }
    }

    /**
     * C2-W-091, C2-W-124: a lost block can leave the blocks around it reading back as others, as an empty item leaves
     * its list a paragraph; each such block is reported too, at the node that did not read back.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function withUnreadLosses(WriteResult $written, Node|array $tree, ?Layout $layout, array $options): WriteResult
    {
        // The loss paths, true for a lost node, and every loss path with its ancestors.
        $lost = [];
        $below = [];
        $structure = false;
        $multilineCode = false;
        foreach ($written->diagnostics as $entry) {
            if ($entry->code === 'writer-refused') {
                return $written;
            }
            $at = (string)$entry->path;
            $structure = $structure || $entry->code === 'structure-unspellable';
            if ($entry->code === 'field-unspellable' && str_ends_with($at, '/value')) {
                $node = $this->nodeAt($tree, substr($at, 0, -6));
                $value = $this->nodeRead->string($node, 'value');
                $multilineCode = $multilineCode || ($this->nodeRead->is($node, NodeType::Code) && is_string($value)
                    && str_contains($value, "\n"));
            }
            $lost[$at] = ($lost[$at] ?? false) || $entry->code === 'structure-unspellable';
            for (; $at !== '' && !isset($below[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $below[$at] = true;
            }
            $below[''] = true;
        }
        if ((!$structure && !$multilineCode) || !$this->comparableShape($tree)) {
            return $written;
        }
        $read = $this->compare->tree($this->compare->unpositioned($written->source, $options));
        unset($read['srcByteLength'], $read['stages']);
        $w = new State($this->facts(null), false, false, $this->text, $this->compare);
        $expected = LineEndBlanks::trimmed($tree, $this->tableFormats($layout, $options));
        $this->unreadBlocks($expected, $read, '', $lost, $below, $w, !$structure);
        $this->unreadReferenceKeys($expected, $read, '', $lost, $w);

        // A tree the reader rejects reads back with the fields a parse fills, so its read-back proves no misread.
        return $w->losses === [] || !$this->readerAccepts($tree, $options) ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, [...$written->diagnostics, ...$w->losses]));
    }

    /**
     * C2-W-075: losing an inner node does not excuse a different key on its enclosing collapsed reference.
     * The block comparison above deliberately skips fields below a structure loss, so compare these keys separately.
     *
     * @param array<mixed> $expected
     * @param array<mixed>|null $read
     * @param string $path
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function unreadReferenceKeys(Node|array $expected, ?array $read, string $path, array $lost, State $w): void
    {
        if ($read === null || $this->nodeRead->kind($expected) !== $this->nodeRead->kind($read)) {
            return;
        }
        if ($this->referenceKeyChanged($expected, $read) && !isset($lost[$path . '/key'])) {
            $w->lose($path, 'link', 'key');
        }
        $this->unreadReferenceChildren($expected, $read, $path, $lost, $w);
        $caption = $this->nodeRead->node($expected, 'caption');
        $readCaption = $this->nodeRead->node($read, 'caption');
        if ($caption instanceof Node || is_array($caption)) {
            $this->unreadReferenceKeys(
                $caption,
                is_array($readCaption) ? $readCaption : null,
                $path . '/caption',
                $lost,
                $w,
            );
        }
    }

    /**
     * @param array<mixed> $expected
     * @param array<mixed> $read
     * @param string $path
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function unreadReferenceChildren(Node|array $expected, array $read, string $path, array $lost, State $w): void
    {
        $readChildren = $this->nodeRead->childList($read);
        $readAt = 0;
        $previousText = false;
        foreach ($this->nodeRead->childList($expected) as $at => $child) {
            $childPath = $path . '/children/' . $at;
            if ($this->unreadReferenceChildWasOmitted($child, $childPath, $lost)) {
                continue;
            }
            $isText = $this->nodeRead->is($child, NodeType::Text);
            if ($isText && $previousText) {
                continue;
            }
            $actual = $readChildren[$readAt++] ?? null;
            $this->unreadReferenceKeys($child, is_array($actual) ? $actual : null, $path . '/children/' . $at, $lost, $w);
            $previousText = $isText;
        }
    }

    /**
     * A lost child shifts later read-back siblings. An empty text node with a lost value and a lost structure have no
     * matching read-back node, so neither consumes an index in the key comparison.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $child
     * @param string $path
     * @param array<string, bool> $lost
     */
    private function unreadReferenceChildWasOmitted(Node|array $child, string $path, array $lost): bool
    {
        return ($lost[$path] ?? false)
            || ($this->nodeRead->is($child, NodeType::Text) && $this->nodeRead->string($child, 'value') === ''
                && isset($lost[$path . '/value']));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $expected
     * @param array<mixed> $read
     */
    private function referenceKeyChanged(Node|array $expected, array $read): bool
    {
        return $this->nodeRead->is($expected, NodeType::Link)
            && in_array($this->nodeRead->string($expected, 'refForm'), ['collapsed', 'shortcut'], true)
            && $this->nodeRead->string($expected, 'refForm') === ($this->nodeRead->string($read, 'refForm'))
            && $this->nodeRead->string($expected, 'key') !== null
            && $this->nodeRead->string($expected, 'key') !== ($this->nodeRead->string($read, 'key'));
    }

    /**
     * The importer can skip the full supplied-tree readback. A collapsed key still needs the same check after writing.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $tree
     * @param array<string, mixed> $options
     */
    private function withReferenceKeyLosses(WriteResult $written, Node|array $tree, array $options): WriteResult
    {
        if (!$this->hasCollapsedReference($tree)) {
            return $written;
        }
        $read = $this->compare->tree($this->compare->unpositioned($written->source, $options));
        $w = new State($this->facts(null), false, false, $this->text, $this->compare);
        $lost = [];
        foreach ($written->diagnostics as $entry) {
            $lost[(string)$entry->path] = true;
        }
        $this->unreadReferenceKeys($tree, $read, '', $lost, $w);

        return $w->losses === [] ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, [...$written->diagnostics, ...$w->losses]));
    }

    /**
     * @param array<mixed> $node
     */
    private function hasCollapsedReference(Node|array $node): bool
    {
        $refForm = $this->nodeRead->string($node, 'refForm');
        if ($this->nodeRead->is($node, NodeType::Link) && in_array($refForm, ['collapsed', 'shortcut'], true)) {
            return true;
        }
        foreach ($this->nodeRead->childList($node) as $child) {
            if ($this->hasCollapsedReference($child)) {
                return true;
            }
        }

        $caption = $this->nodeRead->node($node, 'caption');

        return $caption !== null && $this->hasCollapsedReference($caption);
    }

    /**
     * @param array<mixed> $expected
     * @param array<mixed>|null $read
     * @param string $path
     * @param array<string, bool> $lost The loss paths, true for a lost node.
     * @param array<string, true> $below The loss paths and their ancestors.
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param bool $detectExtra Whether a multiline code field loss can have split its block.
     */
    private function unreadBlocks(
        Node|array $expected,
        ?array $read,
        string $path,
        array $lost,
        array $below,
        State $w,
        bool $detectExtra,
    ): void {
        if ($lost[$path] ?? false) {
            return;
        }
        $type = Kinds::of($expected);
        $name = $type->value ?? '';
        $kept = $this->keptChildren($expected, $path, $lost);
        $pruned = $this->nodeRead->children($expected) === null ? $expected
            : $this->nodeRead->withChildren($expected, array_values($kept));
        if ($read !== null && $this->nodeRead->equal($pruned, $read)) {
            return;
        }
        if ($read === null || !isset(self::UNREAD_CONTAINERS[$name]) || $this->nodeRead->kind($read) !== $type) {
            // A leaf that holds a loss differs by that loss alone.
            if ($read === null || isset(self::UNREAD_CONTAINERS[$name]) || !isset($below[$path])) {
                $w->lose($path, $name, null);
            }

            return;
        }
        $readChildren = array_values($this->nodeRead->childList($read));
        $prunedFields = $pruned instanceof Node
            ? (new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->fields($pruned) : $pruned;
        unset($prunedFields['children'], $read['children']);
        // A field that reads back otherwise is that field's loss; the children are compared on.
        foreach ($this->changedFields($prunedFields, $read) as $field) {
            if (!isset($below[$path . '/' . $field])) {
                $w->lose($path, $name, $field);
            }
        }
        if ($detectExtra && count($readChildren) > count($kept)) {
            // A lost field can split the containing block into additional blocks. The field report alone does not
            // describe the resulting structural loss (C2-W-117).
            $w->lose($path, $name, null);

            return;
        }
        $this->unreadChildren($kept, $readChildren, $lost, $below, $w, $detectExtra);
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param array<string, bool> $lost
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<mixed>> The children of `$node` that are not lost, by path.
     */
    private function keptChildren(Node|array $node, string $path, array $lost): array
    {
        $kept = [];
        foreach ($this->nodeRead->childList($node) as $at => $child) {
            if (!($lost[$path . '/children/' . $at] ?? false)) {
                $kept[$path . '/children/' . $at] = $child;
            }
        }

        return $kept;
    }

    /**
     * @param array<mixed> $expected
     * @param array<mixed> $read
     *
     * @return array<string> The fields equality compares that differ.
     */
    private function changedFields(array $expected, array $read): array
    {
        $expected = (array)TreeEquality::normalize($expected);
        $read = (array)TreeEquality::normalize($read);
        $changed = [];
        foreach ($expected + $read as $field => $_) {
            if (($expected[$field] ?? null) !== ($read[$field] ?? null)) {
                $changed[] = (string)$field;
            }
        }

        return $changed;
    }

    /**
     * A block that reads back as several shifts the blocks behind it, so they are matched from the end.
     *
     * @param array<string, \MarkupCarve\Carve\Ast\Node|array<mixed>> $kept The children that are not lost, by path.
     * @param array<mixed> $read
     * @param array<string, bool> $lost
     * @param array<string, true> $below
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param bool $detectExtra Whether a multiline code field loss can have split its block.
     */
    private function unreadChildren(array $kept, array $read, array $lost, array $below, State $w, bool $detectExtra): void
    {
        $paths = array_keys($kept);
        $children = array_values($kept);
        $n = count($children);
        $m = count($read);
        $head = 0;
        while (
            $head < $n && $head < $m && (is_array($read[$head]) || $read[$head] instanceof Node)
            && $this->nodeRead->equal($children[$head], $read[$head])
        ) {
            $head++;
        }
        $tail = 0;
        while (
            $tail < $n - $head && $tail < $m - $head
            && (is_array($read[$m - 1 - $tail]) || $read[$m - 1 - $tail] instanceof Node)
            && $this->nodeRead->equal($children[$n - 1 - $tail], $read[$m - 1 - $tail])
        ) {
            $tail++;
        }
        for ($i = $head; $i < $n - $tail; $i++) {
            $readChild = $i < $m - $tail ? $read[$i] ?? null : null;
            $this->unreadBlocks(
                $children[$i],
                is_array($readChild) ? $readChild : null,
                (string)$paths[$i],
                $lost,
                $below,
                $w,
                $detectExtra,
            );
        }
    }

    /**
     * The tree without the root fields `rootLosses()` reports.
     *
     * @phpstan-return ($tree is array ? array<string, mixed> : \MarkupCarve\Carve\Ast\Generated\Document)
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document|array<string, mixed> $tree
     *
     * @return \MarkupCarve\Carve\Ast\Generated\Document|array<string, mixed>
     */
    private function withoutRootFields(Document|array $tree): Document|array
    {
        if ($tree instanceof Document) {
            $standard = ['carve.source', 'carve.style', 'carve.annotation', 'carve.identity'];
            $items = array_intersect_key($tree->data === null ? [] : $tree->data->items, array_flip($standard));

            return $tree->withMetadata(null)->withAttrs(null)->withDir(null)->withLang(null)
                ->withData($items === [] ? null : new DocumentData($items));
        }
        unset($tree['metadata'], $tree['attrs'], $tree['lang'], $tree['dir']);
        if (is_array($tree['data'] ?? null)) {
            $standard = ['carve.source', 'carve.style', 'carve.annotation'];
            $tree['data'] = array_intersect_key($tree['data'], array_flip($standard));
            if ($tree['data'] === []) {
                unset($tree['data']);
            }
        }

        return $tree;
    }

    /**
     * C2-W-011, C2-W-117: root `metadata` has no spelling; a frontmatter node is raw text and never reads back as
     * `fields`.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private function rootLosses(Document|array $tree, State $w): void
    {
        if ($tree instanceof Document) {
            $this->rootDocumentLosses($tree, $w);

            return;
        }
        $metadata = is_array($tree['metadata'] ?? null) ? $tree['metadata'] : [];
        foreach (array_keys($metadata) as $field) {
            $w->lose('', 'document', 'metadata/' . $field);
        }
        foreach (['attrs', 'lang', 'dir'] as $field) {
            if (isset($tree[$field])) {
                $w->lose('', 'document', $field);
            }
        }
        foreach (is_array($tree['data'] ?? null) ? array_keys($tree['data']) : [] as $name) {
            if (!in_array($name, ['carve.source', 'carve.style', 'carve.annotation'], true)) {
                $w->lose('', 'document', 'data/' . $name);
            }
        }
    }

    private function rootDocumentLosses(Document $tree, State $w): void
    {
        foreach ($tree->metadata === null ? [] : (array)$tree->metadata as $field => $value) {
            if ($value !== null) {
                $w->lose('', 'document', 'metadata/' . $field);
            }
        }
        foreach (['attrs', 'lang', 'dir'] as $field) {
            if ($tree->{$field} !== null) {
                $w->lose('', 'document', $field);
            }
        }
        foreach (array_keys($tree->data === null ? [] : $tree->data->items) as $name) {
            if (!in_array($name, ['carve.source', 'carve.style', 'carve.annotation', 'carve.identity'], true)) {
                $w->lose('', 'document', 'data/' . $name);
            }
        }
    }
}
