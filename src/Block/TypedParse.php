<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\Extension\ClaimScan;
use MarkupCarve\Carve\Include\TypedExpander;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\Layout\TypedLayoutBuilder;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\ParseResult;
use MarkupCarve\Carve\Writer\ReadbackScope;

/**
 * One parse that builds readonly nodes as the block parser closes its frames, with no engine tree.
 *
 * @internal
 */
final readonly class TypedParse
{
    /**
     * @param \MarkupCarve\Carve\Options $options
     * @param bool $transformsRun The caller runs the registered document transforms on the parse itself.
     */
    public function __construct(private Options $options, private bool $transformsRun = false)
    {
    }

    /**
     * Extensions that can claim a node of the source take the engine parse; without the source only a parse with no
     * extension is taken. Includes are expanded here only with no extension, whose claims in an included file the
     * scan of the source does not see, and fall back on a shape `TypedIncludeFallback` refuses.
     */
    public function takes(?string $source = null): bool
    {
        $extensions = $this->options->extensions;
        $unclaimed = $extensions === [] || ($source !== null && (new ClaimScan($extensions, $this->transformsRun))->unclaimed($source));

        return $unclaimed && ($extensions === [] || $this->options->includeResolver === null);
    }

    /**
     * The source layout of expanded includes is the engine's still.
     */
    public function takesLayout(?string $source = null): bool
    {
        return $this->takes($source) && $this->options->includeResolver === null;
    }

    /**
     * @param string $source
     * @param bool $positions
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines Filled with the own lines of captioned blocks.
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope The link keys and abbreviations of an outer document,
     *   in place of the source's own (`Engine::parseInScope()`).
     */
    public function parse(string $source, bool $positions, ?OwnLines $ownLines = null, ?ReadbackScope $scope = null): ParseResult
    {
        return $this->run($source, $positions, null, $ownLines, $scope);
    }

    /**
     * The parse with its source-layout record (C2-L-001, C2-L-003); its tree carries positions.
     */
    public function withLayout(string $source): LayoutResult
    {
        $facts = new LayoutFacts();
        // The walk holds the whole tree; a collector run there finds no garbage, as in the parse.
        $gc = gc_enabled();
        gc_disable();
        try {
            $parsed = $this->run($source, true, $facts);
            $layout = (new TypedLayoutBuilder($source, $facts))->build($parsed->tree);
        } finally {
            if ($gc) {
                gc_enable();
            }
        }

        $record = (new LayoutDecoder())->layout($layout);

        return new LayoutResult($parsed->tree, $record, $parsed->diagnostics, $parsed->suppressedDiagnostics);
    }

    private function run(
        string $source,
        bool $positions,
        ?LayoutFacts $layout,
        ?OwnLines $ownLines = null,
        ?ReadbackScope $scope = null,
    ): ParseResult {
        $gc = gc_enabled();
        gc_disable();
        try {
            $includes = $this->options->includeResolver !== null;
            $expander = $includes ? new TypedExpander($this->options, $positions, $this->options->headingIds) : null;
            $sink = new TypedTreeSink(
                $source,
                $positions,
                $this->options->headingIds,
                $includes,
                $layout,
                $ownLines,
                $expander,
                scope: $scope,
                symbols: $this->options->symbols,
            );
            $parser = new BlockParser($sink);
            $parser->parse($source);
            $doc = $sink->root;
            assert($doc !== null);
            (new PlusEventStore())->remember($doc, $parser->plusEvents);
            unset($parser);
            // A use reads `{{`, as an include does.
            $snippets = $sink->hasSnippetDefinition || str_contains($source, '{{');
            $entries = array_map(
                static fn (TypedDiagnostic $entry): Diagnostic => $entry->toPublic(),
                $sink->findings->finish($doc),
            );
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
        [$entries, $suppressed] = Cap::apply($entries, $this->options, false);
        TypedSources::remember(
            $doc,
            $positions ? $source : null,
            $this->options->headingIds,
            $includes,
            $snippets,
            $expander->sources ?? [],
        );

        return new ParseResult($doc, $entries, $suppressed);
    }
}
