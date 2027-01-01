<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Layout\Layout;

/**
 * Public entry points for the canonical writer. Each call owns its session.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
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
     * @param array<string, DecodedValue> $tree A decoded 2.0 tree.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout A layout record (`source-layout.md`).
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied False for the importer's own trees (`$readsSupplied`).
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function writeWithDiagnostics(
        Node|array $tree,
        ?Layout $layout = null,
        array $options = [],
        bool $readsSupplied = true,
    ): WriteResult {
        $session = new WriteSession();

        return $session->writeWithDiagnostics($tree, $layout, $options, $readsSupplied);
    }

    /**
     * The source of a bare candidate and its text and inline-node source positions for C2-W-088.
     *
     * @param array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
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
        Node|array $tree,
        ?Layout $layout = null,
        array $options = [],
        array $escapes = [],
        bool $mark = true,
    ): array {
        $session = new WriteSession();

        return $session->bareCandidate($tree, $layout, $options, $escapes, $mark);
    }

    /**
     * C2-X-026: the canonical spelling of a list of blocks as a document body, final line feed included, `''` when
     * empty. The blocks are decoded AST JSON; their losses are in the diagnostic form.
     *
     * @param array<DecodedValue> $blocks
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout Facts of the blocks, by their path in a document of them.
     *
     * @return string
     */
    public static function writeBlocks(array $blocks, array $options = [], ?Layout $layout = null): string
    {
        $session = new WriteSession();

        return $session->writeBlocks($blocks, $options, $layout);
    }

    /**
     * @param array<DecodedValue> $blocks
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function writeBlocksWithDiagnostics(array $blocks, array $options = [], ?Layout $layout = null): WriteResult
    {
        $session = new WriteSession();

        return $session->writeBlocksWithDiagnostics($blocks, $options, $layout);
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
     * @param array<string, DecodedValue> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     *
     * @return string
     */
    public static function write(Node|array $tree, ?Layout $layout = null, array $options = []): string
    {
        $session = new WriteSession();

        return $session->write($tree, $layout, $options);
    }

    /**
     * `carve fmt`: parse with the sidecar, then write (C2-W-001, C2-W-087).
     *
     * @param string $source
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout A record to use in place of the one this parse gives.
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function formatWithDiagnostics(string $source, array $options = [], ?Layout $layout = null): WriteResult
    {
        $session = new WriteSession();

        return $session->formatWithDiagnostics($source, $options, $layout);
    }

    /**
     * @param string $source
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return string
     */
    public static function format(string $source, array $options = [], ?Layout $layout = null): string
    {
        $session = new WriteSession();

        return $session->format($source, $options, $layout);
    }
}
