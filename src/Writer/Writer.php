<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Public entry points for the canonical writer. Each call owns its session.
 *
 * @internal
 */
final class Writer
{
    /**
     * @var array<string, true>
     */
    public const REFUSING_CODES = WriteSession::REFUSING_CODES;

    /**
     * C2-W-134: the nearest source and the report.
     *
     * @param array<string, mixed> $tree A decoded 2.0 tree.
     * @param array<mixed>|null $layout A layout record (`source-layout.md`).
     * @param array<string, mixed> $options
     * @param bool $readsSupplied False for the importer's own trees (`$readsSupplied`).
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function writeWithDiagnostics(
        array $tree,
        ?array $layout = null,
        array $options = [],
        bool $readsSupplied = true,
    ): WriteResult {
        $session = new WriteSession();

        return $session->writeWithDiagnostics($tree, $layout, $options, $readsSupplied);
    }

    /**
     * The layout of a group of top-level blocks written as a document of its own (`Check\TreeGroupWriter`).
     *
     * @internal
     *
     * @param array<mixed> $layout
     * @param array<int, int> $map
     *
     * @return array<mixed>|null
     */
    public static function groupLayout(array $layout, array $map): ?array
    {
        $session = new WriteSession();

        return $session->groupLayout($layout, $map);
    }

    /**
     * `rootIndex()` for `isolatedBlock()`, built once per tree.
     *
     * @param array<mixed>|null $layout
     *
     * @return array{array<int, mixed>, array<int, array<array{int, int}>>, array<int>}
     */
    public static function layoutIndex(?array $layout): array
    {
        $session = new WriteSession();

        return $session->layoutIndex($layout);
    }

    /**
     * Top-level child `$index` as a document of its own, at index 0, followed by the link definitions of the tree when
     * it holds a reference: its tree and layout. The C2-W-125 retest reads it instead of the whole document.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array{array<int, mixed>, array<int, array<array{int, int}>>, array<int>} $index `layoutIndex()`
     * @param int $child
     *
     * @return array{array<string, mixed>, array<mixed>|null}
     */
    public static function isolatedBlock(array $tree, ?array $layout, array $index, int $child): array
    {
        $session = new WriteSession();

        return $session->isolatedBlock($tree, $layout, $index, $child);
    }

    /**
     * The source of a bare candidate and its text and inline-node source positions for C2-W-088.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param bool $mark
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>
     * }
     */
    public static function bareCandidate(
        array $tree,
        ?array $layout = null,
        array $options = [],
        array $escapes = [],
        bool $mark = true,
    ): array {
        $session = new WriteSession();

        return $session->bareCandidate($tree, $layout, $options, $escapes, $mark);
    }

    /**
     * A marked group candidate used only for its text and node ranges.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param array{string, bool}|null $known The bare source of these inputs and the repair flag its write left.
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes?: string,
     *     nodeTypes?: list<string>
     * }
     */
    public static function rangeCandidate(array $tree, ?array $layout, array $options, array $escapes, ?array $known = null): array
    {
        $session = new WriteSession();

        return $session->rangeCandidate($tree, $layout, $options, $escapes, $known);
    }

    /**
     * The source of `bareCandidate()`, without the marked write that maps its positions.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     */
    public static function bareSource(array $tree, ?array $layout, array $options, array $escapes): string
    {
        $session = new WriteSession();

        return $session->bareSource($tree, $layout, $options, $escapes);
    }

    /**
     * The `$bareRepaired` the writes so far left, null while the writes of a check are recorded.
     */
    public static function repairFlag(): ?bool
    {
        $session = new WriteSession();

        return $session->repairFlag();
    }

    public static function restoreRepairFlag(bool $flag): void
    {
        $session = new WriteSession();
        $session->restoreRepairFlag($flag);
    }

    /**
     * `bareCandidate()` of a bare source already written with these escapes.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param string $bare
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>
     * }
     */
    public static function markedCandidate(array $tree, ?array $layout, array $options, array $escapes, string $bare): array
    {
        $session = new WriteSession();

        return $session->markedCandidate($tree, $layout, $options, $escapes, $bare);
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
    public static function writeBlocks(array $blocks, array $options = []): string
    {
        $session = new WriteSession();

        return $session->writeBlocks($blocks, $options);
    }

    /**
     * @param array<mixed> $blocks
     * @param array<string, mixed> $options
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function writeBlocksWithDiagnostics(array $blocks, array $options = []): WriteResult
    {
        $session = new WriteSession();

        return $session->writeBlocksWithDiagnostics($blocks, $options);
    }

    /**
     * C2-W-134: the entries a call that returns only source throws on.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function refusing(array $diagnostics): array
    {
        $session = new WriteSession();

        return $session->refusing($diagnostics);
    }

    /**
     * C2-W-134: the source alone; a loss throws.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     *
     * @return string
     */
    public static function write(array $tree, ?array $layout = null, array $options = []): string
    {
        $session = new WriteSession();

        return $session->write($tree, $layout, $options);
    }

    /**
     * `carve fmt`: parse with the sidecar, then write (C2-W-001, C2-W-087).
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<mixed>|null $layout A record to use in place of the one this parse gives.
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function formatWithDiagnostics(string $source, array $options = [], ?array $layout = null): WriteResult
    {
        $session = new WriteSession();

        return $session->formatWithDiagnostics($source, $options, $layout);
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<mixed>|null $layout
     *
     * @return string
     */
    public static function format(string $source, array $options = [], ?array $layout = null): string
    {
        $session = new WriteSession();

        return $session->format($source, $options, $layout);
    }
}
