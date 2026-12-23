<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-088: where Stage B leaves only a structural loss, the write is tried once more with the ordinary group repair,
 * and that write is kept when it has no loss (carve-js `recoverStructuralLoss`, write.ts).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteStructuralRecovery
{
    /**
     * @var array<string, true> The codes a recovery write may settle. A `fmt` write reports a lost node as a refusal.
     */
    private const RECOVERABLE_CODES = ['structure-unspellable' => true, 'writer-refused' => true];

    /**
     * Whether the write in progress is the recovery, whose groups skip Stage B.
     */
    private bool $legacyRecovery = false;

    /**
     * Whether the write in progress already works on a tree without unhosted fields.
     */
    private bool $hosted = false;

    /**
     * The core readings of the write in progress, where its tree declares an extension.
     */
    private ?CoreSources $coreSources = null;

    /**
     * @var int The splices after which `writeSpliced()` writes the tree as it is.
     */
    private const SPLICE_ROUNDS = 4;

    /**
     * @var string The label of a collapsed reference that starts with a caret, bare or escaped.
     */
    private const CARET_LABEL = '/\[\\\\?\^[^\]]*\]\[\]/';

    /**
     * Whether the group passes write a group that lost a node once more beside a bare `^[` (`pendingNoteRetry()`).
     */
    private bool $noteRetry = false;

    /**
     * C2-W-134: the nearest source and the report.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree A readonly tree, or a decoded 2.0 tree.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout A layout record (`source-layout.md`).
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied False for the importer's own trees.
     */
    public function writeWithDiagnostics(
        Node|array $tree,
        ?Layout $layout = null,
        array $options = [],
        bool $readsSupplied = true,
    ): WriteResult {
        // A parse gives no such field unless an extension made it.
        if ($this->hosted || ($this->parsedSource !== null && !isset($options['extensions']))) {
            return $this->writeRecovered($tree, $layout, $options, $readsSupplied);
        }
        $this->hosted = true;
        try {
            $tree = (new WriterInput())->node($tree);
            $tree = $tree instanceof Document ? $this->withCoreSources($tree, $options) : $tree;
            if (!$tree instanceof Document || !(new UnhostedFields($this->nodeRead, false, []))->in($tree)) {
                return $this->writeSpliced($tree, $layout, $options, $readsSupplied);
            }

            return $this->writeWithoutUnhosted($tree, $layout, $options, $readsSupplied);
        } finally {
            $this->hosted = false;
            $this->coreSources = null;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, DecodedValue> $options
     */
    private function withCoreSources(Document $tree, array $options): Document
    {
        // A tree declares each extension with a qualified name that it holds (C2-A-124).
        if (($tree->extensions ?? []) === []) {
            return $tree;
        }
        $state = new State([], false, false, $this->text, $this->compare);
        $children = $this->nodeRead->childList($tree);
        $this->collect($children, $state);
        $state->rememberExtensionDefinitions($children);
        $state->beginRepairDocument($children);
        $state->beginRepairGroup($tree);
        $this->coreSources = new CoreSources($this->nodeRead, $state, array_filter(
            is_array($options['extensions'] ?? null) ? $options['extensions'] : [],
            static fn ($extension): bool => is_object($extension) || is_string($extension),
        ));
        try {
            return $this->coreSources->in($tree);
        } catch (RepairRefused) {
            // The write of the extensions meets the same limit and reports it (C2-W-133).
            return $tree;
        }
    }

    /**
     * C2-X-049: an extension that keeps such a field and does not read back is written as its fallback, without the field.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeWithoutUnhosted(Document $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        $failed = [];
        do {
            $fields = new UnhostedFields($this->nodeRead, ($options['extensions'] ?? []) !== [], $failed);
            $written = $this->writeSpliced($fields->without($tree), $layout, $options, $readsSupplied);
            $refused = $fields->refused($written);
            $failed += $refused;
        } while ($refused !== []);

        // A left out field parts the texts beside it (C2-A-040).
        return $this->withJoinedTextLosses($tree, $fields->withLosses($tree, $written), $options);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Ast\Node|null $read The read-back, where one is at hand.
     */
    private function withJoinedTextLosses(Node $tree, WriteResult $written, array $options, ?Node $read = null): WriteResult
    {
        if ($written->diagnostics === []) {
            return $written;
        }

        $found = (new JoinedTextLosses($this->nodeRead, $written))
            ->with($tree, $read ?? $this->compare->unpositioned($written->source, $options));

        return $found === $written ? $written : new WriteResult($found->source, EntryOrder::sort($tree, $found->diagnostics));
    }

    /**
     * The write of `$tree` with the fallbacks in the place of the extensions whose source does not read back there.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     * @param int $rounds The splices before this one: a fallback can keep the next source from reading back.
     */
    private function writeSpliced(
        Node|array $tree,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
        int $rounds = 0,
    ): WriteResult {
        if ($tree instanceof Document && $this->coreSources?->mayMisplace() === true) {
            $fallbacks = new SplicedFallbacks($this->nodeRead, $tree);
            $spliced = $fallbacks->without($this->misplaced($tree, $layout, $options));
            if ($spliced !== null) {
                $moved = $layout === null ? null : $this->movedLayout($layout, $fallbacks);

                return $fallbacks->restored($fallbacks->replaced() && $rounds < self::SPLICE_ROUNDS
                    ? $this->writeSpliced($spliced, $moved, $options, $readsSupplied, $rounds + 1)
                    : $this->writeRecovered($spliced, $moved, $options, $readsSupplied));
            }
        }

        return $this->writeRecovered($tree, $layout, $options, $readsSupplied);
    }

    /**
     * The record with the paths of the spliced tree, without the entries of the replaced extensions.
     */
    private function movedLayout(Layout $layout, SplicedFallbacks $fallbacks): Layout
    {
        $nodes = [];
        foreach ($layout->nodes as $entry) {
            $moved = $this->remappedEntry($entry, $fallbacks->splicedPath(...));
            if ($moved !== null) {
                $nodes[] = $moved;
            }
        }

        return $layout->withNodes($nodes);
    }

    /**
     * The losses of one write without its checks, which reports each source that does not read back where it stands.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function misplaced(Document $tree, ?Layout $layout, array $options): array
    {
        try {
            return $this->writeInternal($tree, $layout, $options, null)->diagnostics;
        } catch (RepairRefused) {
            // The checked write meets the same limit and reports it (C2-W-133).
            return [];
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeRecovered(Node|array $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        $written = $this->structurallyRecovered($tree, $layout, $options, $readsSupplied);
        if (
            $written->diagnostics === [] || $this->legacyRecovery || $this->noteRetry
            || !str_contains($written->source, Atom::NOTE) || preg_match(self::CARET_LABEL, $written->source) !== 1
        ) {
            return $written;
        }
        // C2-I-089: the note rounds come after every other form lost a node; they keep escapes those do without.
        $this->noteRetry = true;
        try {
            $retry = $this->writeOnceWithDiagnostics($tree, $layout, $options, $readsSupplied);
        } finally {
            $this->noteRetry = false;
        }

        return count($retry->diagnostics) < count($written->diagnostics) ? $retry : $written;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function structurallyRecovered(
        Node|array $tree,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
    ): WriteResult {
        $written = $this->writeOnceWithDiagnostics($tree, $layout, $options, $readsSupplied);
        if ($this->legacyRecovery || !$this->onlyStructuralLoss($written)) {
            return $written;
        }
        $this->legacyRecovery = true;
        try {
            $recovered = $this->writeOnceWithDiagnostics($tree, $layout, $options, $readsSupplied);
        } finally {
            $this->legacyRecovery = false;
        }

        return $recovered->diagnostics === [] ? $recovered : $written;
    }

    private function onlyStructuralLoss(WriteResult $written): bool
    {
        if ($written->diagnostics === []) {
            return false;
        }
        foreach ($written->diagnostics as $entry) {
            if (!isset(self::RECOVERABLE_CODES[$entry->code->value])) {
                return false;
            }
        }

        return true;
    }
}
