<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\DistinctNodes;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\ClaimLog;
use MarkupCarve\Carve\Extension\ClaimScan;
use MarkupCarve\Carve\Extension\RefusedClaimReport;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Extension\TypedClaims;
use MarkupCarve\Carve\Html\Typed\TypedResultWriter;
use MarkupCarve\Carve\Html\Typed\TypedViewResolver;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Include\TypedExpander;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Layout\ClaimedFacts;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\Layout\TypedLayoutBuilder;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\ParseResult;
use MarkupCarve\Carve\Resolve\ResolveResults;
use MarkupCarve\Carve\Writer\ReadbackScope;

/**
 * One parse that builds readonly nodes as the block parser closes its frames, with no engine tree.
 *
 * @internal
 */
final readonly class TypedParse
{
    /**
     * @param \MarkupCarve\Carve\EngineOptions $options
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $renderQuotes The quote glyphs of the render
     *   the parse runs in: a claim writes plain text with them (`Claim::$quotes`), and heading ids and keys resolve with
     *   them as the render resolves them.
     * @param bool $claimPositions A parse without positions still gives them to the nodes a claim transform is handed,
     *   as the engine parse does (C2-A-138).
     * @param \MarkupCarve\Carve\Extension\SlotCopies $slotCopies What a claim does with the caption and slot copies the
     *   resolve touched.
     * @param \MarkupCarve\Carve\Extension\ClaimLog|null $claimLog Receives the transform calls of a claim pass that
     *   completed.
     */
    public function __construct(
        private Options $options,
        private ?array $renderQuotes = null,
        private bool $claimPositions = false,
        private SlotCopies $slotCopies = SlotCopies::Refused,
        private ?ClaimLog $claimLog = null,
    ) {
    }

    /**
     * No extension can claim a node of the source; without the source only a parse with no extension. Claims in an
     * included file are read by the claim pass, which `takesClaimed()` admits.
     */
    public function takes(?string $source = null): bool
    {
        $extensions = $this->options->extensions;

        return $extensions === [] || ($source !== null && (new ClaimScan($extensions))->unclaimed($source));
    }

    /**
     * A source an extension may claim, which the typed claim pass reads.
     */
    public function takesClaimed(): bool
    {
        return $this->options->extensions !== [];
    }

    /**
     * The source layout, of expanded includes too.
     */
    public function takesLayout(?string $source = null): bool
    {
        return $this->takes($source);
    }

    /**
     * @param string $source
     * @param bool $positions
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines Filled with the own lines of captioned blocks.
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope The link keys and abbreviations of an outer document,
     *   in place of the source's own (`Engine::parseInScope()`).
     * @param bool $findings Whether the caller reads the diagnostics; a render that reports none skips them.
     */
    public function parse(
        string $source,
        bool $positions,
        ?OwnLines $ownLines = null,
        ?ReadbackScope $scope = null,
        bool $findings = true,
    ): ParseResult {
        return $this->run($source, $positions, null, $ownLines, $scope, findings: $findings);
    }

    /**
     * The parse with its source-layout record (C2-L-001, C2-L-003). The record is built from positions; a tree
     * without them is the positioned tree with its positions dropped (C2-A-138).
     *
     * @param string $source
     * @param bool $positions
     * @param bool $textPositions Whether inline texts and soft breaks keep positions, which the record never reads.
     */
    public function withLayout(string $source, bool $positions = true, bool $textPositions = true): LayoutResult
    {
        $parsed = $this->withLayoutEntries($source, $textPositions);
        $record = (new LayoutDecoder())->built($parsed->record);
        $tree = $positions ? $parsed->tree : $this->unplaced($parsed->tree);

        return new LayoutResult($tree, $record, $parsed->diagnostics, $parsed->suppressedDiagnostics);
    }

    /**
     * `withLayout()` with positions, for a caller that reads the layout entries as arrays (carve-php#7243).
     */
    public function withLayoutEntries(string $source, bool $textPositions = true): LayoutEntries
    {
        $facts = new LayoutFacts();
        // The walk holds the whole tree; a collector run there finds no garbage, as in the parse.
        $gc = gc_enabled();
        gc_disable();
        try {
            $parsed = $this->run($source, true, $facts, textPositions: $textPositions);
            $layout = (new TypedLayoutBuilder($source, $facts))->build($parsed->tree);
        } finally {
            if ($gc) {
                gc_enable();
            }
        }

        return new LayoutEntries($parsed->tree, $layout, $parsed->diagnostics, $parsed->suppressedDiagnostics);
    }

    /**
     * The tree without positions, with the parse facts of a parse that read none.
     */
    private function unplaced(Document $tree): Document
    {
        $origin = TypedSources::origin($tree);
        $copy = (new Unplaced())->of($tree);
        if ($origin !== null) {
            TypedSources::remember(
                $copy,
                null,
                $origin->headingIds,
                $origin->includes,
                $origin->snippets,
                $origin->includeSources,
                $origin->rendered,
                quotes: $origin->quotes,
                keyTexts: $origin->keyTexts,
            );
        }

        return $copy;
    }

    private function run(
        string $source,
        bool $positions,
        ?LayoutFacts $layout,
        ?OwnLines $ownLines = null,
        ?ReadbackScope $scope = null,
        bool $textPositions = true,
        bool $findings = true,
    ): ParseResult {
        // C2-H-062: a render of the tree writes the own line of a captioned block, which only the parse sees.
        $ownLines ??= $positions ? new OwnLines() : null;
        $gc = gc_enabled();
        gc_disable();
        try {
            $includes = $this->options->includeResolver !== null;
            // A claim in an included file, which the scan of the source does not see, hands its transform a positioned
            // node as the engine does (C2-A-138): such a parse reads positions and drops them after the claims.
            $placed = !$positions && $this->claimPositions && $includes && $this->options->extensions !== [];
            $expander = $includes
                ? new TypedExpander($this->options, $positions || $placed, $this->options->headingIds, $this->renderQuotes)
                : null;
            $claimScope = !$positions && !$placed && $this->claimPositions ? $this->claimScope($source) : null;
            $sink = new TypedTreeSink(
                $source,
                $positions || $placed,
                $this->options->headingIds,
                $includes,
                $layout,
                $ownLines,
                $expander,
                scope: $scope,
                symbols: $this->options->symbols,
                claimScope: $claimScope,
                quotes: $this->renderQuotes,
                textPositions: $textPositions,
                findingsRead: $findings,
            );
            $parser = new BlockParser($sink);
            $parser->parse($source, depth: $scope->depth ?? 0);
            $doc = $sink->root;
            assert($doc !== null);
            $plusEvents = $parser->plusEvents;
            (new PlusEventStore())->remember($doc, $plusEvents);
            unset($parser);
            // A use reads `{{`, as an include does.
            $snippets = $sink->hasSnippetDefinition || str_contains($source, '{{');
            $claims = $this->claims($source, $sink, $expander, $scope);
            $claimed = $claims === null ? null : $this->claimed($doc, $claims);
            $entries = $findings ? $this->entries($sink, $doc, $claims, $claimed) : [];
            $parsedDoc = $doc;
            $changed = $claimed !== null && $claimed !== $doc;
            $unclaimed = $changed && $this->slotCopies === SlotCopies::Linted
                && (str_contains($source, ':::') || str_contains($source, 'carve-lint-')) ? $doc : null;
            $doc = $claimed ?? $doc;
            if ($placed || $claimScope !== null && $this->slotCopies === SlotCopies::Unresolved) {
                // A parse gives its tree as the engine parse does: the positions were for the claim transforms only.
                $doc = (new Unplaced())->of($doc);
            }
            if ($claimed !== null) {
                if ($layout !== null) {
                    (new ClaimedFacts($layout))->carry($parsedDoc, $claimed);
                }
                // The plus forms are source offsets, which the claimed tree keeps.
                (new PlusEventStore())->remember($doc, $plusEvents);
            }
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
        [$entries, $suppressed] = Cap::apply($entries, $this->options, false);
        $this->remember($doc, $positions ? $source : null, $snippets, $expander, $claimed !== null, $ownLines, $sink, $unclaimed);

        return new ParseResult($doc, $entries, $suppressed);
    }

    private function remember(
        Document $doc,
        ?string $source,
        bool $snippets,
        ?TypedExpander $expander,
        bool $claimed,
        ?OwnLines $ownLines,
        TypedTreeSink $sink,
        ?Document $unclaimed,
    ): void {
        TypedSources::remember(
            $doc,
            $source,
            $this->options->headingIds,
            $expander !== null,
            $snippets,
            $expander->sources ?? [],
            $claimed ? [] : null,
            $source === null ? null : $ownLines,
            $this->renderQuotes,
            $sink->positions?->joinedText,
            $unclaimed,
            $snippets ? $sink->keyTexts : [],
        );
    }

    private function claimScope(string $source): ?ClaimScope
    {
        $extensions = $this->options->extensions;
        if ($extensions === [] || (new ClaimScan($extensions))->unclaimed($source)) {
            return null;
        }

        $scope = new ClaimScope($extensions);

        return $scope->empty() ? null : $scope;
    }

    /**
     * C2-X-005: the claim pass of the source, or null when no extension can claim a node of it.
     */
    private function claims(string $source, TypedTreeSink $sink, ?TypedExpander $expander, ?ReadbackScope $scope): ?TypedClaims
    {
        $extensions = $this->options->extensions;
        if ($extensions === [] || $this->unclaimed(new ClaimScan($extensions), $source, $expander)) {
            return null;
        }

        $names = $sink->leaves()->sourceNames;
        $linkKeys = $sink->ownLinkKeys;
        if (($expander->sinks ?? []) !== []) {
            $names = clone $names;
        }
        foreach ($expander->sinks ?? [] as $included) {
            foreach ($included->leaves()->sourceNames as $div => $name) {
                $names[$div] = $name;
            }
            $linkKeys += $included->ownLinkKeys;
        }

        return new TypedClaims(
            $extensions,
            $names,
            $linkKeys,
            $this->renderQuotes,
            $this->slotCopies,
            $expander !== null,
            $this->options->rendered,
            $scope,
        );
    }

    /**
     * The parse findings, with the refused claims of the claim pass (C2-X-050).
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function entries(TypedTreeSink $sink, Document $doc, ?TypedClaims $claims, ?Document $claimed): array
    {
        $entries = array_map(
            static fn (TypedDiagnostic $entry): Diagnostic => $entry->toPublic(),
            $sink->findings->finish($doc, $claims === null || $claimed === $doc ? null : $claims->moves, $this->options->rendered),
        );
        if ($claims === null || $claims->refused() === []) {
            return $entries;
        }

        return $this->withRefused($entries, (new RefusedClaimReport())->entries($claims->refused(), $claims->moves->tree ?? $doc, $doc));
    }

    /**
     * The engine reports a refused claim during the claim pass: after the parse findings, before the duplicate ids it
     * finds once the claims ran.
     *
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $refused
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function withRefused(array $entries, array $refused): array
    {
        if ($refused === []) {
            return $entries;
        }
        foreach ($entries as $at => $entry) {
            if ($entry->code->value === 'duplicate-id') {
                array_splice($entries, $at, 0, $refused);

                return $entries;
            }
        }

        return [...$entries, ...$refused];
    }

    /**
     * No extension can claim a node of the source or of a file it includes.
     */
    private function unclaimed(ClaimScan $scan, string $source, ?TypedExpander $expander): bool
    {
        if (!$scan->unclaimed($source)) {
            return false;
        }
        foreach ($expander->sources ?? [] as $included) {
            if (!$scan->unclaimed($included)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The tree after the claim pass. A parse finding names the node where the pass put it (`ClaimMoves`).
     */
    private function claimed(Document $doc, TypedClaims $claims): Document
    {
        $claimed = $claims->apply($doc);
        if ($claims->resolvesAgain()) {
            $claimed = $this->resolvedAgain($claimed, $claims);
        }
        if ($this->claimLog !== null) {
            $this->claimLog->replay = $claims->replay();
        }

        return $claimed;
    }

    /**
     * The engine resolves after the claims (C2-X-032), visiting the view of each extension node.
     */
    private function resolvedAgain(Document $claimed, TypedClaims $claims): Document
    {
        if ($claims->sharesNodes()) {
            $claimed = (new DistinctNodes())->of($claimed);
        }
        try {
            // A whole tree with snippet uses unread walks every kind and refuses none.
            $resolver = new TypedViewResolver($this->options, wholeTree: true, expandUses: false);
            $resolution = $resolver->resolve($claimed);
            if ($this->slotCopies === SlotCopies::Linted) {
                $resolver->resolveOutsideView($claimed);
            }
        } catch (UnsupportedNode $refused) {
            throw new LogicException('A whole-tree resolve refused a node', 0, $refused);
        }

        // The engine resolves once, after the claims: a node outside the views keeps no result of the parse's resolve.
        return (new TypedResultWriter($resolution, new ResolveResults(columns: false)))->document($claimed);
    }
}
