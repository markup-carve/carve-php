<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\DocumentData;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Lint\EntryOrder as SourceOrder;
use MarkupCarve\Carve\Writer\Check\ReadForms;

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
     * The byte range of each top-level block group, or null unless only blank lines precede the joined lines.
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
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return string
     */
    public function writeBlocks(array $blocks, array $options = [], ?Layout $layout = null): string
    {
        return $this->writeBlocksWithDiagnostics($blocks, $options, $layout)->source;
    }

    /**
     * @param array<mixed> $blocks
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public function writeBlocksWithDiagnostics(array $blocks, array $options = [], ?Layout $layout = null): WriteResult
    {
        $document = [
            'type' => NodeType::Document,
            'astVersion' => AstVersion::CURRENT,
            'children' => (new Kinds())->blocks(array_values($blocks)),
        ];

        $result = $this->writeWithDiagnostics($document, $layout, $options);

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
            fn (Diagnostic $d): bool => isset(self::REFUSING_CODES[$d->code->value]),
        ));
    }

    /**
     * C2-W-134: the source alone; a loss throws.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $tree A readonly tree, or a decoded one.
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
        $parsed = $this->compare->readWithLayout($source, $options, false);
        HeapPages::release();
        // C2-W-103: formatting keeps parse findings even when the canonical source closes an open construct.
        // They stand in the order of C2-W-164, before the losses of the writer.
        $parseDiagnostics = (new SourceOrder())->sort(array_filter(
            $parsed->diagnostics,
            fn (Diagnostic $entry): bool => $entry->code->value !== 'include-no-resolver',
        ));
        // Sharing removes positions. An extension parse cannot be repeated without replaying its claims.
        $shared = new SharedDocument();
        $tree = $parsed->tree;
        $ranges = new FormatLossRanges($this->nodeRead, $source);
        if ($shared->pays($source)) {
            if (isset($options['extensions'])) {
                $ranges->remember($tree);
            }
            $tree = $shared->document($tree);
        }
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

            unset($writeLayout, $shared);
            if (!isset($options['extensions'])) {
                unset($tree);
            }
            $losses = $ranges->locate($written->diagnostics, $tree ?? null, fn (): Document => $this->compare->positioned($source));

            return new WriteResult($written->source, [...$parseDiagnostics, ...$losses]);
        } finally {
            $this->parsedSource = null;
            $this->sourceForWrite = null;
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
     * Adds the abbreviations and link reference keys the blocks define to `w`, scanned once per identical block list.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function collect(array $children, State $w): void
    {
        [$abbreviations, $labels] = $this->text->blockListScans->definitions($children)
            ?? $this->text->blockListScans->rememberDefinitions($children, (new DefinitionKeys($this->nodeRead))->of($children));
        // A union would copy the document's shared definitions on every group write.
        foreach ($abbreviations as $key => $expansion) {
            $w->abbreviations[$key] ??= $expansion;
        }
        foreach ($labels as $key => $_) {
            $w->labels[$key] ??= true;
        }
        if ($labels !== [] && $w->extensions !== []) {
            $w->rememberExtensionDefinitions($children);
        }
    }

    /**
     * C2-W-091, C2-W-124: a lost block can leave the blocks around it reading back as others, as an empty item leaves
     * its list a paragraph; each such block is reported too, at the node that did not read back.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function withUnreadLosses(WriteResult $written, Node $tree, ?Layout $layout, array $options): WriteResult
    {
        $structure = false;
        $multilineCode = false;
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'writer-refused') {
                return $written;
            }
            $structure = $structure || $entry->code->value === 'structure-unspellable';
            $multilineCode = $multilineCode || $this->multilineWarning($tree, $entry);
        }
        if (
            $written->diagnostics === []
            || (!$structure && !$multilineCode && !(new VanishedBlocks($this->nodeRead))->hasEmptyParagraph($tree))
            || !$this->comparableShape($tree)
        ) {
            return $written;
        }
        $read = $this->compare->withForms($this->compare->unpositioned($written->source, $options));
        if ($multilineCode || (str_contains($written->source, Atom::TICK) && str_contains($written->source, "\n"))) {
            $written = $this->reconcileMultilineCode($written, $tree, $read);
            $structure = in_array('structure-unspellable', $written->codes(), true);
        }
        // The loss paths, true for a lost node.
        $lost = [];
        foreach ($written->diagnostics as $entry) {
            $at = (string)$entry->path;
            $lost[$at] = ($lost[$at] ?? false) || $entry->code->value === 'structure-unspellable';
        }
        $w = new State($this->facts(null), false, false, $this->text, $this->compare);
        $expected = $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options));
        $expected = $expected instanceof Document ? $this->asRead($expected, $read, $written->diagnostics) : $expected;
        $changedKeys = (new ReadKeys($this->nodeRead))->changed($expected, $read, $lost);
        $below = $this->withAncestors([...array_keys($lost), ...array_keys($changedKeys, true, true)]);
        $this->unreadBlocks($expected, $read, '', $lost, $below, $w, $multilineCode && !$structure);
        $this->changedKeys($expected, $read, $changedKeys, $lost, $w);

        // A tree the reader rejects reads back with the fields a parse fills, so its read-back proves no misread.
        return $w->losses === [] || !$this->readerAccepts($tree, $options) ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, [...$written->diagnostics, ...$w->losses]));
    }

    /**
     * @param array<int|string> $paths
     *
     * @return array<string, true> The paths and their ancestors.
     */
    private function withAncestors(array $paths): array
    {
        $all = $paths === [] ? [] : ['' => true];
        foreach ($paths as $path) {
            for ($at = (string)$path; $at !== '' && !isset($all[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $all[$at] = true;
            }
        }

        return $all;
    }

    /**
     * A text node that reads back with its value and structure intact, but without one of its fields, has lost that
     * field, even if the group repair first reported the whole node (C2-W-117).
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    private function withUnspelledTextField(WriteResult $written, Node $tree): WriteResult
    {
        $candidates = [];
        foreach ($written->diagnostics as $at => $entry) {
            $node = $entry->code->value === 'structure-unspellable' && $entry->path !== null
                ? $this->nodeAt($tree, $entry->path) : null;
            if ($node instanceof Text) {
                $candidates[$at] = $node;
            }
        }
        if ($candidates === []) {
            return $written;
        }
        $read = $this->compare->unpositioned($written->source);
        $diagnostics = $written->diagnostics;
        foreach ($candidates as $at => $node) {
            $entry = $diagnostics[$at];
            $other = $this->nodeAt($read, (string)$entry->path);
            if (!$other instanceof Text) {
                continue;
            }
            $field = $this->unspelledTextField($node, $other);
            if ($field === null) {
                continue;
            }
            $diagnostics[$at] = new Diagnostic(
                new RecordCode(
                    'field-unspellable',
                ),
                $entry->severity,
                $entry->channel,
                'Carve source cannot spell the ' . $field . ' field of a text node here',
                $entry->path . '/' . $field,
                $entry->range,
                $entry->file,
            );
        }

        return new WriteResult($written->source, $diagnostics);
    }

    private function unspelledTextField(Text $expected, Text $read): ?string
    {
        if ($expected->value !== $read->value) {
            return null;
        }
        $changed = null;
        foreach (['attrs', 'data', 'metadata', 'dir', 'lang', 'id'] as $field) {
            $expectedValue = $this->nodeRead->field($expected, $field);
            $readValue = $this->nodeRead->field($read, $field);
            if ($expectedValue == $readValue) {
                continue;
            }
            if ($changed !== null || $expectedValue === null || $readValue !== null) {
                return null;
            }
            $changed = $field;
        }

        return $changed;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node $read
     * @param array<string, bool> $changed What `ReadKeys` gives.
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function changedKeys(Node $expected, Node $read, array $changed, array $lost, State $w): void
    {
        foreach ($changed as $path => $isChanged) {
            if ($isChanged && !isset($lost[$path])) {
                $w->lose(substr($path, 0, -strlen('/key')), 'link', 'key');
            }
        }
        $this->unreadReferenceKeys($expected, $read, '', $lost + $changed, $w);
    }

    /**
     * C2-W-075: losing an inner node does not excuse a different key on its enclosing collapsed reference.
     * The block comparison above deliberately skips fields below a structure loss, so compare these keys separately.
     *
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node|null $read
     * @param string $path
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function unreadReferenceKeys(Node $expected, ?Node $read, string $path, array $lost, State $w): void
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
        if ($caption instanceof Node) {
            $this->unreadReferenceKeys(
                $caption,
                $readCaption instanceof Node ? $readCaption : null,
                $path . '/caption',
                $lost,
                $w,
            );
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node $read
     * @param string $path
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function unreadReferenceChildren(Node $expected, Node $read, string $path, array $lost, State $w): void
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
            $this->unreadReferenceKeys($child, $actual instanceof Node ? $actual : null, $path . '/children/' . $at, $lost, $w);
            $previousText = $isText;
        }
    }

    /**
     * A lost child shifts later read-back siblings. An empty text node with a lost value and a lost structure have no
     * matching read-back node, so neither consumes an index in the key comparison. Nor does a vanished block.
     *
     * @param \MarkupCarve\Carve\Ast\Node $child
     * @param string $path
     * @param array<string, bool> $lost
     */
    private function unreadReferenceChildWasOmitted(Node $child, string $path, array $lost): bool
    {
        return ($lost[$path] ?? false)
            || ($this->nodeRead->is($child, NodeType::Text) && $this->nodeRead->string($child, 'value') === ''
                && isset($lost[$path . '/value']))
            || (new VanishedBlocks($this->nodeRead))->has($child);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node $read
     */
    private function referenceKeyChanged(Node $expected, Node $read): bool
    {
        return $this->nodeRead->is($expected, NodeType::Link)
            && in_array($this->nodeRead->string($expected, 'refForm'), Position::CONTENT_KEYS, true)
            && $this->nodeRead->string($expected, 'refForm') === ($this->nodeRead->string($read, 'refForm'))
            && $this->nodeRead->string($expected, 'key') !== null
            && $this->nodeRead->string($expected, 'key') !== ($this->nodeRead->string($read, 'key'));
    }

    /**
     * The importer can skip the full supplied-tree readback. A collapsed key still needs the same check after writing.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, mixed> $options
     */
    private function withReferenceKeyLosses(WriteResult $written, Node $tree, array $options): WriteResult
    {
        if (!$this->hasCollapsedReference($tree)) {
            return $written;
        }
        $read = $this->compare->withForms($this->compare->unpositioned($written->source, $options));
        $w = new State($this->facts(null), false, false, $this->text, $this->compare);
        $lost = [];
        foreach ($written->diagnostics as $entry) {
            $lost[(string)$entry->path] = true;
        }
        $changedKeys = (new ReadKeys($this->nodeRead))->changed($tree, $read, $lost);
        $this->changedKeys($tree, $read, $changedKeys, $lost, $w);

        return $w->losses === [] ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, [...$written->diagnostics, ...$w->losses]));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function hasCollapsedReference(Node $node): bool
    {
        $refForm = $this->nodeRead->string($node, 'refForm');
        if ($this->nodeRead->is($node, NodeType::Link) && in_array($refForm, Position::CONTENT_KEYS, true)) {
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
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node|null $read A node of a read-back `CompareSession::withForms()` gave.
     * @param string $path
     * @param array<string, bool> $lost The loss paths, true for a lost node.
     * @param array<string, true> $below The loss paths and their ancestors.
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param bool $detectExtra Whether a multiline code field loss can have split its block.
     */
    private function unreadBlocks(
        Node $expected,
        ?Node $read,
        string $path,
        array $lost,
        array $below,
        State $w,
        bool $detectExtra,
    ): void {
        if ($this->reportedBlockLoss($expected, $read, $path, $lost)) {
            return;
        }
        $type = Kinds::of($expected);
        $name = $type->value ?? '';
        $kept = $this->keptChildren($expected, $path, $lost);
        // A paragraph absent only because its last supplied child was lost
        // has no second loss at the wrapper (C2-W-124).
        if (
            $read === null && $name === 'paragraph'
            && ($this->nodeRead->isPlainEmptyParagraph($expected) || (isset($below[$path]) && $kept === []))
        ) {
            return;
        }
        $pruned = $this->pruned($expected, $kept);
        if ($read !== null && $pruned !== null && $this->readEqual($pruned, $read)) {
            return;
        }
        if ($read === null || !isset(self::UNREAD_CONTAINERS[$name]) || $this->nodeRead->kind($read) !== $type) {
            // A leaf that holds a loss differs by that loss alone.
            if ($read === null || isset(self::UNREAD_CONTAINERS[$name]) || !isset($below[$path])) {
                $w->lose($path, $name, null);
            }

            return;
        }
        $kept = $this->withoutVanished($kept, $w);
        $readChildren = array_values($this->nodeRead->childList($read));
        $prunedFields = (new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->fields($pruned ?? $expected);
        $readFields = $this->readForm($read);
        // A parse declares the extensions it finds, so a declaration is lost with its nodes alone.
        unset($prunedFields['children'], $readFields['children'], $prunedFields['extensions'], $readFields['extensions']);
        // A field that reads back otherwise is that field's loss; the children are compared on.
        foreach ($this->changedFields($prunedFields, $readFields) as $field) {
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
        $below += (new ReadForms())->markedParagraphs($expected, $path, $lost);
        $this->unreadChildren($kept, $readChildren, $lost, $below, $w, $detectExtra);
    }

    /**
     * `$node` without its lost children; null where its kind cannot hold the rest, as a snippet definition whose only
     * child is lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $kept
     */
    private function pruned(Node $node, array $kept): ?Node
    {
        if ($this->nodeRead->children($node) === null) {
            return $node;
        }
        try {
            return $this->nodeRead->withChildren($node, array_values($kept));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, bool> $lost
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node> The children of `$node` that are not lost, by path.
     */
    private function keptChildren(Node $node, string $path, array $lost): array
    {
        $kept = [];
        foreach ($this->nodeRead->childList($node) as $at => $child) {
            $childPath = $path . '/children/' . $at;
            if (
                !($lost[$childPath] ?? false)
                && !$this->lostParagraphBody($child, $childPath, $lost)
            ) {
                $kept[$childPath] = $child;
            }
        }

        return $kept;
    }

    /**
     * C2-W-117, C2-W-124: `$kept` without the blocks that read back as none, whose loss nothing has reported yet.
     *
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $kept
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function withoutVanished(array $kept, State $w): array
    {
        $vanished = new VanishedBlocks($this->nodeRead);
        foreach ($kept as $path => $child) {
            if ($vanished->has($child)) {
                $w->lose((string)$path, Kinds::name($child), null);
                unset($kept[$path]);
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
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $kept The children that are not lost, by path.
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
            $head < $n && $head < $m && $read[$head] instanceof Node
            && $this->readEqual($children[$head], $read[$head])
        ) {
            $head++;
        }
        $tail = 0;
        while (
            $tail < $n - $head && $tail < $m - $head
            && $read[$m - 1 - $tail] instanceof Node
            && $this->readEqual($children[$n - 1 - $tail], $read[$m - 1 - $tail])
        ) {
            $tail++;
        }
        $shift = 0;
        for ($i = $head; $i < $n - $tail; $i++) {
            $readChild = $read[$i + $shift] ?? null;
            while (
                $shift < $m - $n && $readChild instanceof Node
                && (!isset($below[$paths[$i]]) || $readChild->type() !== $children[$i]->type())
                && !$this->readEqual($children[$i], $readChild)
            ) {
                $shift++;
                $readChild = $read[$i + $shift] ?? null;
            }
            $other = $i + $shift < $m - $tail && $readChild instanceof Node ? $readChild : null;
            $this->unreadBlocks($children[$i], $other, (string)$paths[$i], $lost, $below, $w, $detectExtra);
        }
    }

    /**
     * Whether a supplied node reads back as the read-back node `$read`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node $read
     */
    private function readEqual(Node $expected, Node $read): bool
    {
        $arrays = new ReadonlyInput(kinds: true, nodeIds: false);

        return TreeEquality::equal($arrays->subtree($expected), $this->readForm($read));
    }

    /**
     * The array form of a read-back node, the root without the fields only a parse fills.
     *
     * @return array<string, mixed>
     */
    private function readForm(Node $read): array
    {
        $form = $this->compare->form($read);
        if ($read instanceof Document) {
            unset($form['srcByteLength'], $form['stages']);
        }

        return $form;
    }

    /**
     * The tree without the root fields `rootLosses()` reports.
     */
    private function withoutRootFields(Document $tree): Document
    {
        $standard = ['carve.source', 'carve.style', 'carve.annotation', 'carve.identity'];
        $items = array_intersect_key($tree->data === null ? [] : $tree->data->items, array_flip($standard));

        return $tree->withMetadata(null)->withAttrs(null)->withDir(null)->withLang(null)->withResources(null)
            ->withData($items === [] ? null : new DocumentData($items));
    }

    /**
     * C2-W-011, C2-W-117: root `metadata` and `resources` have no spelling; a frontmatter node is raw text and never
     * reads back as `fields`.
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
        foreach (['attrs', 'lang', 'dir', 'resources'] as $field) {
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
        foreach (['attrs', 'lang', 'dir', 'resources'] as $field) {
            if ($this->nodeRead->has($tree, $field)) {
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
