<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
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
     * Whether the write in progress lost unhosted fields, which its result does not name.
     */
    private bool $unhosted = false;

    /**
     * Whether the tree of the write in progress may hold one of `OmittedNodes`.
     */
    private bool $mayOmit = false;

    /**
     * Whether the supplied tree holds adjacent texts.
     */
    private bool $splitTexts = false;

    /**
     * Whether the supplied tree may hold blanks that `writeTrimmed()` leaves out.
     */
    private bool $endsLineBlank = false;

    /**
     * Whether a value in a table cell of the supplied tree may hold a line feed.
     */
    private bool $feedsCellLine = false;

    /**
     * The scan of the supplied tree, until the write of that tree takes it.
     */
    private ?SuppliedScan $scan = null;

    /**
     * The core readings of the write in progress, where its tree declares an extension.
     */
    private ?CoreSources $coreSources = null;

    /**
     * A tree may be written this often to settle its extension sources, or until its writes hold `SOURCE_BYTES`, so the
     * cost stays linear in long text.
     *
     * @var int
     */
    private const SOURCE_ROUNDS = 8;

    /**
     * @var int
     */
    private const SOURCE_BYTES = 1 << 15;

    private int $sourceRounds = 0;

    /**
     * @var array<string> A text `^[` and the start of a pair that it can keep from opening, each bare or escaped.
     */
    private const NOTE_AND_PAIR = ['/\^\\\\?\[/', '/\[\\\\?\^/'];

    /**
     * Whether the group passes write a group that lost a node once more beside a bare `^[` (`pendingNoteRetry()`,
     * `spellNoteBrackets()`).
     */
    private bool $noteRetry = false;

    /**
     * Whether a write met a group that `$noteRetry` would write otherwise.
     */
    private bool $notesToRetry = false;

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
        if ($this->hosted) {
            return $this->writeRecovered($tree, $layout, $options, $readsSupplied);
        }
        if ($this->parsedSource === null) {
            $tree = (new WriterInput())->node($tree);
        }
        $this->scan = $tree instanceof Document && ($this->parsedSource === null || isset($options['extensions']))
            ? new SuppliedScan($this->nodeRead, $tree) : null;
        $limit = $tree instanceof Document && $this->scan?->hasWideSpans() === true ? new SpanLimit($this->nodeRead, $tree) : null;
        $limited = $limit?->tree();
        if ($limited !== null) {
            return $limit->reported($this->writeWithDiagnostics($limited, $layout, $options, $readsSupplied));
        }
        // A parse gives no such field unless an extension made it.
        $written = $this->parsedSource !== null && !isset($options['extensions'])
            ? $this->writeRecovered($tree, $layout, $options, $readsSupplied)
            : $this->writeHosted($tree, $layout, $options, $readsSupplied);
        if ($written->diagnostics !== [] && $this->parsedSource === null && $tree instanceof Document) {
            $spans = new SpelledSpans($this->nodeRead, $tree);
            $marked = $spans->tree();
            $written = $marked === null ? $this->withNamedLosses($tree, $written, $options, $readsSupplied)
                : $spans->located($this->withNamedLosses($marked, $spans->placed($written), $options, $readsSupplied));
        }
        $bare = $this->inNoteForms($written->source, $options);

        return $bare === $written->source ? $written : new WriteResult($bare, $written->diagnostics);
    }

    /**
     * The write of `$tree` with the losses and the table rows that another loss hides.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function withNamedLosses(Document $tree, WriteResult $written, array $options, bool $readsSupplied): WriteResult
    {
        $parse = fn (string $source): Document => $this->compare->positioned($source, $options);
        $written = (new IndependentLosses($this->nodeRead))->with(
            $tree,
            $written,
            fn (Document $spelled): WriteResult => $this->writeHosted($spelled, null, $options, $readsSupplied),
            $parse,
        );
        $aligned = ($options['alignTables'] ?? false) === true;
        if (!$aligned && $this->fieldsOnly->covers($tree, $written)) {
            return $written;
        }

        return (new TableRepair(
            $this->nodeRead,
            fn (Document $tables, Layout $layout): WriteResult => $this->writeHosted($tables, $layout, $options, $readsSupplied),
            $parse,
            $aligned,
        ))->with($tree, $written);
    }

    /**
     * The written source with the escapes and the alt texts beside a text `^[` in the form they have there.
     *
     * @param string $source
     * @param array<string, DecodedValue> $options
     */
    private function inNoteForms(string $source, array $options): string
    {
        $bare = (new BareNoteCarets($this->compare, $this->nodeRead, $options))->in($source);

        return (new NoteAlts($this->compare, $this->nodeRead, $this->text, $options))->in($bare);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeHosted(Node|array $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        $this->hosted = true;
        try {
            $tree = (new WriterInput())->node($tree);
            if (!$tree instanceof Document) {
                return $this->writeRecovered($tree, $layout, $options, $readsSupplied);
            }

            return (new FieldReports($this->nodeRead))->settled(
                $tree,
                $this->writeSnippetLines($tree, $layout, $options, $readsSupplied),
            );
        } finally {
            $this->hosted = false;
            $this->scan = null;
            $this->unhosted = false;
            $this->mayOmit = false;
            $this->splitTexts = false;
            $this->endsLineBlank = false;
            $this->feedsCellLine = false;
            $this->coreSources = null;
            $this->sourceRounds = 0;
        }
    }

    /**
     * The write of `$tree` with each snippet value on one line. The fallback of an extension changes only where its source
     * is lost, because the source is compared with the node (C2-X-049).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeSnippetLines(Document $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        $failed = [];
        do {
            $this->sourceRounds = 0;
            $snippets = new SnippetLines($this->nodeRead, $failed);
            $children = $snippets->children($tree);
            if ($children === null) {
                $written = $this->writeScanned($tree, $layout, $options, $readsSupplied);
            } else {
                $lines = $this->nodeRead->withChildren($tree, $children);
                $written = $this->writeScanned($lines, $snippets->layout($layout), $options, $readsSupplied);
                $written = new WriteResult($written->source, $snippets->losses($written->diagnostics));
            }
            $refused = $snippets->refused($written->diagnostics);
            $failed += $refused;
        } while ($refused !== []);

        return $children === null ? $written : new WriteResult($written->source, EntryOrder::sort($tree, $written->diagnostics));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeScanned(Document $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        $core = $this->withCoreSources($tree, $options);
        $scan = $this->scan?->isOf($core) === true ? $this->scan : new SuppliedScan($this->nodeRead, $core);
        $this->scan = null;
        if (!$scan->mayHoldBlankBody()) {
            return $this->writeAsScanned($scan, $core, $layout, $options, $readsSupplied);
        }
        $bodies = new EmptyBodies($this->nodeRead);
        $filled = $bodies->filled($core);
        $written = $filled === null
            ? $this->writeAsScanned($scan, $core, $layout, $options, $readsSupplied)
            : $this->writeFilled($bodies, $filled, $layout, $options, $readsSupplied);
        // The supplied tree has the fallbacks of the core sources.
        $sourceless = $bodies->withoutRefusedSources($tree, $written);
        if ($sourceless !== null) {
            return $this->writeScanned($sourceless, $layout, $options, $readsSupplied);
        }

        return $filled === null && !$bodies->hasEmptyNotes() ? $written : $bodies->withLosses($tree, $written);
    }

    /**
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param \Closure(string): ?string $path The place of a node in the written tree.
     */
    private function placedLayout(?Layout $layout, Closure $path): ?Layout
    {
        return (new MovedLayout($path))->of($layout);
    }

    /**
     * The write of `$filled`, which `$bodies` made, with its losses at the paths of the supplied tree.
     *
     * @param \MarkupCarve\Carve\Writer\EmptyBodies $bodies
     * @param \MarkupCarve\Carve\Ast\Node\Document $filled
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeFilled(
        EmptyBodies $bodies,
        Document $filled,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
    ): WriteResult {
        $moved = $this->placedLayout($layout, $bodies->filledPath(...));

        return $bodies->located(
            $this->writeAsScanned(new SuppliedScan($this->nodeRead, $filled), $filled, $moved, $options, $readsSupplied),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Writer\SuppliedScan $scan
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeAsScanned(
        SuppliedScan $scan,
        Document $tree,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
    ): WriteResult {
        $spans = $scan->hasSpans() ? new SpelledSpans($this->nodeRead, $tree) : null;
        $marked = $spans?->tree();
        if ($spans !== null && $marked !== null) {
            return $spans->located(
                $this->writeWithSpans($scan, $marked, $this->placedLayout($layout, $spans->writtenPath(...)), $options, $readsSupplied),
            );
        }

        return $this->writeWithSpans($scan, $tree, $layout, $options, $readsSupplied);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\SuppliedScan $scan
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeWithSpans(
        SuppliedScan $scan,
        Document $tree,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
    ): WriteResult {
        $this->mayOmit = $scan->mayOmit();
        $this->splitTexts = $scan->hasSplitTexts();
        $this->endsLineBlank = $scan->endsLineBlank();
        $this->feedsCellLine = $scan->feedsCellLine();
        $this->unhosted = $scan->hasUnhosted();

        return $this->unhosted
            ? $this->writeWithoutUnhosted($tree, $layout, $options, $readsSupplied)
            : $this->writeOmitting($tree, $layout, $options, $readsSupplied);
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
            $written = $this->writeOmitting($fields->without($tree), $layout, $options, $readsSupplied);
            $refused = $fields->refused($written);
            // Such an extension is written as its fallback without a source.
            $this->mayOmit = $this->mayOmit || $refused !== [];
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
        $read ??= $this->compare->unpositioned($written->source, $options);
        if ($this->fieldsOnly->in($tree, $written, $read)) {
            return $written;
        }
        $found = (new CellBreakLosses($this->nodeRead, $written))->with($tree, $read);
        $found = (new LineBlockLosses($this->nodeRead, $found))->with($tree, $read);
        $found = (new JoinedTextLosses($this->nodeRead, $found))->with($tree, $read);

        return $found === $written ? $written : new WriteResult($found->source, EntryOrder::sort($tree, $found->diagnostics));
    }

    /**
     * The write of `$tree` without the nodes that no source holds. A fallback may bring in more of them.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     * @param bool $spliced Whether `$tree` already has the fallbacks of `writeSpliced()`.
     */
    private function writeOmitting(
        Document $tree,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
        bool $spliced = false,
    ): WriteResult {
        if ($this->mayOmit || $spliced) {
            $fallbacks = new SplicedFallbacks($this->nodeRead, $tree);
            // The comments go first: what stands beside them decides whether another node is written as nothing.
            $omitted = new OmittedNodes($this->nodeRead);
            $comments = (new LineBlockComments($this->nodeRead))->in($tree);
            $kept = $fallbacks->omitting($comments ?: $omitted->in($tree));
            if ($kept !== null) {
                $moved = $this->placedLayout($layout, $fallbacks->splicedPath(...));
                $written = $fallbacks->restored($this->writeOmitting($kept, $moved, $options, $readsSupplied, $spliced));
                $written = $omitted->withSlotLosses($tree, (new LineBlockLosses($this->nodeRead, $written))->withoutKept($tree));

                return $this->withLazyComments($tree, $comments, $written, $layout, $options, $readsSupplied);
            }
        }

        $written = $this->splitTexts || $this->unhosted || $this->mayOmit || $spliced
            ? $this->writeJoined($tree, $layout, $options, $readsSupplied, $spliced)
            : $this->writeSpliced($tree, $layout, $options, $readsSupplied);
        $sourceless = (new RefusedLineSources($this->nodeRead, $written))->without($tree);
        if ($sourceless === null) {
            return $written;
        }
        $this->mayOmit = true;

        return $this->writeOmitting($sourceless, $layout, $options, $readsSupplied, $spliced);
    }

    /**
     * C2-B-024: a comment before an extension whose source is refused ends its line where the fallback writes nothing. The
     * tree is then written once more with the fallbacks in place.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> $comments What `LineBlockComments` left out, by path.
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function withLazyComments(
        Document $tree,
        array $comments,
        WriteResult $written,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
    ): WriteResult {
        $fallbacks = new SplicedFallbacks($this->nodeRead, $tree, $this->coreSources);
        $spliced = $comments === [] || $this->coreSources === null ? null : $fallbacks->without($written->diagnostics);
        if ($spliced === null) {
            return $written;
        }
        $left = (new LineBlockComments($this->nodeRead))->in($spliced);
        foreach (array_keys(array_filter($comments)) as $path) {
            if (!array_key_exists((string)$fallbacks->splicedPath($path), $left)) {
                $moved = $this->placedLayout($layout, $fallbacks->splicedPath(...));

                return $fallbacks->restored($this->writeOmitting($spliced, $moved, $options, $readsSupplied, true));
            }
        }

        return $written;
    }

    /**
     * The write of `$tree` with each run of texts joined. A loss of a joined text stands at the first of the run, so where
     * the texts on their own give the same source, the losses of that write name the text that changed (C2-W-124).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     * @param bool $spliced
     */
    private function writeJoined(Document $tree, ?Layout $layout, array $options, bool $readsSupplied, bool $spliced): WriteResult
    {
        $write = function (SplitTexts $texts) use ($tree, $layout, $options, $readsSupplied, $spliced): WriteResult {
            $joined = $texts->join($tree);
            $moved = $texts->layout($layout);

            return $texts->supplied($spliced
                ? $this->writeReadSources($joined, $moved, $options, $readsSupplied)
                : $this->writeSpliced($joined, $moved, $options, $readsSupplied));
        };
        $texts = new SplitTexts($this->nodeRead);
        $rounds = $this->sourceRounds;
        $written = $write($texts);
        $named = $texts->named($written);
        if ($named === []) {
            return $written;
        }
        $this->sourceRounds = $rounds;
        $apart = $write(new SplitTexts($this->nodeRead, $named));

        return $apart->source === $written->source ? $apart : $this->withJoinedTextLosses($tree, $written, $options);
    }

    /**
     * The write of `$tree` with the fallbacks in the place of the extensions whose source does not read back there.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeSpliced(Document $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        // A registered source that fails its own test shows only in a write.
        $written = $this->coreSources?->mayMisplace() === true ? null : $this->writeReadSources($tree, $layout, $options, $readsSupplied);
        if ($this->coreSources !== null && $written?->diagnostics !== []) {
            $fallbacks = new SplicedFallbacks($this->nodeRead, $tree);
            $spliced = $fallbacks->without($written->diagnostics ?? $this->misplaced($tree, $layout, $options));
            if ($spliced !== null) {
                $moved = $this->placedLayout($layout, $fallbacks->splicedPath(...));

                return $fallbacks->restored($this->writeOmitting($spliced, $moved, $options, $readsSupplied, true));
            }
        }

        return $written ?? $this->writeReadSources($tree, $layout, $options, $readsSupplied);
    }

    /**
     * The write of `$tree` in which each extension source that the text does not give back is written as its fallback. A
     * fallback can end or open the place of the source behind it, so each round settles one source of a leaf.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeReadSources(Document $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        $written = $this->writeRecovered($tree, $layout, $options, $readsSupplied);
        $rounds = max(self::SOURCE_ROUNDS, intdiv(self::SOURCE_BYTES, max(1, strlen($written->source))));
        if ($written->diagnostics === [] || $this->coreSources?->hasCores() !== true || $this->sourceRounds >= $rounds - 1) {
            return $written;
        }
        $sources = new UnreadSources($this->nodeRead);
        $unread = $sources->in($tree, $written, $this->compare->unpositioned($written->source, $options));
        $unread += $this->unreadLines($tree, $sources, $sources->missing($unread), $options, $readsSupplied);
        $fallbacks = new SplicedFallbacks($this->nodeRead, $tree, $this->coreSources);
        $spliced = $fallbacks->withoutUnread($unread);
        if ($spliced === null) {
            return $written;
        }
        $this->sourceRounds++;
        $moved = $this->placedLayout($layout, $fallbacks->splicedPath(...));

        return $fallbacks->restored($this->writeOmitting($spliced, $moved, $options, $readsSupplied, true));
    }

    /**
     * The losses of the sources that do not read back in their own line either, where a leaf has several such lines.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\UnreadSources $sources
     * @param array<string, list<string>> $missing
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function unreadLines(Document $tree, UnreadSources $sources, array $missing, array $options, bool $readsSupplied): array
    {
        $lines = new UnreadLines($this->nodeRead, $tree, $missing);
        $document = $lines->document();
        if ($document === null) {
            return [];
        }
        $rounds = $this->sourceRounds;
        $this->sourceRounds = 0;
        try {
            return $lines->losses($this->writeReadSources($document, null, $options, $readsSupplied), $sources);
        } finally {
            $this->sourceRounds = $rounds;
        }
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
        $trimmedOnly = $this->writeTrimmedOnly($tree, $layout, $options, $readsSupplied);
        if ($trimmedOnly !== null) {
            return $trimmedOnly;
        }
        $written = $this->noteRecovered($tree, $layout, $options, $readsSupplied);
        if (!$tree instanceof Node || $this->legacyRecovery || $this->noteRetry || ($written->diagnostics === [] && !$this->unhosted)) {
            return $written;
        }
        if ($this->fieldsOnly->covers($tree, $written)) {
            return $written;
        }
        $trimmed = $this->writeTrimmed($tree, $layout, $options, $readsSupplied);
        if ($trimmed !== null) {
            return $trimmed;
        }
        if ($written->diagnostics === []) {
            return $written;
        }
        $spaces = new LineEndSpaces($this->nodeRead, $written->diagnostics);
        $spelled = $tree instanceof Document ? $spaces->spelled($tree) : null;
        if ($spelled !== null) {
            $written = $this->writeRecovered($spelled, $spaces->layout($layout), $options, $readsSupplied);

            return new WriteResult($written->source, EntryOrder::sort($tree, $spaces->losses($written->diagnostics)));
        }
        // The fields it adds follow from the losses, so no recovery is measured by them.
        $found = (new MovedTextLosses($this->nodeRead))
            ->with($tree, $written, $this->compare->unpositioned($written->source, $options));

        return $found === $written ? $written : new WriteResult($found->source, EntryOrder::sort($tree, $found->diagnostics));
    }

    /**
     * The write of `$tree` without the blanks that end a line where its own write is certain to lose something, which
     * `writeRecovered()` then throws away.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeTrimmedOnly(Node|array $tree, ?Layout $layout, array $options, bool $readsSupplied): ?WriteResult
    {
        $first = $this->endsLineBlank && $this->parsedSource === null && !$this->legacyRecovery && !$this->noteRetry;

        return $first && $tree instanceof Document && (new UnreadableShapes())->in($tree)
            ? $this->writeTrimmed($tree, $layout, $options, $readsSupplied) : null;
    }

    /**
     * C2-W-151: the write of `$tree` without the blanks that end a line, or null where it holds none. Without them, what
     * stands before them ends the line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function writeTrimmed(Node $tree, ?Layout $layout, array $options, bool $readsSupplied): ?WriteResult
    {
        $removed = [];
        $trimmed = $this->parsedSource === null && $tree instanceof Document
            ? $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed) : $tree;
        if ($trimmed === $tree) {
            return null;
        }
        $written = $this->writeRecovered($trimmed, LineEndBlanks::remapLayout($layout, $removed), $options, $readsSupplied);

        return $removed === [] ? $written
            : new WriteResult($written->source, (new SuppliedLossPaths($removed))->losses($written->diagnostics));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function noteRecovered(Node|array $tree, ?Layout $layout, array $options, bool $readsSupplied): WriteResult
    {
        $outer = $this->notesToRetry;
        $this->notesToRetry = false;
        try {
            $written = $this->structurallyRecovered($tree, $layout, $options, $readsSupplied);
        } finally {
            $toRetry = $this->notesToRetry;
            $this->notesToRetry = $outer || $toRetry;
        }
        if (
            !$toRetry || $written->diagnostics === [] || $this->legacyRecovery || $this->noteRetry
            || preg_match(self::NOTE_AND_PAIR[0], $written->source) !== 1
            || preg_match(self::NOTE_AND_PAIR[1], $written->source) !== 1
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
     * @phpstan-impure
     *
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
        if (
            $this->legacyRecovery || !$this->onlyStructuralLoss($written)
            || ($tree instanceof Document && (new UnreadableShapes())->in($tree))
        ) {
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

    /**
     * A changed reference key beside a structural loss can come from it, so it keeps no write from the recovery.
     */
    private function onlyStructuralLoss(WriteResult $written): bool
    {
        $isStructural = false;
        foreach ($written->diagnostics as $entry) {
            $isRecoverable = isset(self::RECOVERABLE_CODES[$entry->code->value]);
            if (!$isRecoverable && !str_ends_with((string)$entry->path, '/key')) {
                return false;
            }
            $isStructural = $isStructural || $isRecoverable;
        }

        return $isStructural;
    }
}
