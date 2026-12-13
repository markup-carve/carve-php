<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * C2-H-022, C2-H-131: the `headingIds` value an export resolves a tree with, so a reference resolves where its HTML
 * resolves it. Ported from carve-js `exportHeadingIds` in `src/export/common.ts`.
 *
 * @internal
 */
final class ExportHeadingIds
{
    /**
     * @var array<\MarkupCarve\Carve\Option\HeadingIds>
     */
    private const SLUG_MODES = [
        HeadingIds::KeepCase,
        HeadingIds::Lower,
        HeadingIds::Ascii,
        HeadingIds::AsciiLower,
        HeadingIds::AsciiStrict,
        HeadingIds::AsciiStrictLower,
    ];

    /**
     * A resolved tree keeps the ids of its parse. Those ids predate snippet expansion, so a tree with snippet uses
     * regenerates them under the value it was resolved with while its ids still carry it; otherwise an id that fits
     * several values takes the first. A tree that was never resolved takes keep-case.
     *
     * @param \MarkupCarve\Carve\Node $document The tree before snippet expansion.
     * @param \MarkupCarve\Carve\Node|null $original The caller's tree `$document` was copied from.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     *
     * @return \MarkupCarve\Carve\Option\HeadingIds|null Null keeps the heading ids the tree holds.
     */
    public static function of(Node $document, ?Node $original = null, ?array $quotes = null): ?HeadingIds
    {
        $stages = $document->f['stages'] ?? null;
        if (!is_array($stages) || !in_array('referenceResolution', $stages, true)) {
            return HeadingIds::KeepCase;
        }
        // The parse already knows a tree without snippet uses, as the snippet expander reads it.
        if ($document->includeSources === [] && ($document->layout['parsedSnippetUse'] ?? true) === false) {
            return null;
        }
        $snippetUses = false;
        $headings = [];
        Exporter::eachNode($document, function (Node $node) use (&$snippetUses, &$headings): void {
            if ($node->type === 'snippet_use') {
                $snippetUses = true;
            } elseif ($node->type === 'heading') {
                $attrs = $node->attrs();
                if (!$attrs instanceof Attrs || $attrs->id === null) {
                    $headings[] = $node;
                }
            }
        });
        if (!$snippetUses) {
            return null;
        }

        return $headings === [] ? HeadingIds::KeepCase
            : self::carriedMode($headings, Resolver::resolvedHeadingIds($original ?? $document), $quotes);
    }

    /**
     * The `headingIds` value whose slugs the generated ids of `$headings` carry.
     *
     * @param array<\MarkupCarve\Carve\Node> $headings The headings without an authored id.
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $resolved The value the tree was resolved with, if known.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     *
     * @return \MarkupCarve\Carve\Option\HeadingIds
     */
    private static function carriedMode(array $headings, ?HeadingIds $resolved, ?array $quotes): HeadingIds
    {
        $generated = [];
        foreach ($headings as $heading) {
            $id = $heading->f['generatedId'] ?? null;
            if (is_string($id)) {
                $generated[] = [$id, $heading];
            }
        }
        if ($generated === []) {
            return HeadingIds::Off;
        }
        // A tree edited after its resolve may no longer carry the value it was resolved with.
        if ($resolved !== null && $resolved !== HeadingIds::Off && self::carries($generated, $resolved, $quotes)) {
            return $resolved;
        }
        foreach (self::SLUG_MODES as $mode) {
            if (self::carries($generated, $mode, $quotes)) {
                return $mode;
            }
        }

        return HeadingIds::KeepCase;
    }

    /**
     * @param array<array{0: string, 1: \MarkupCarve\Carve\Node}> $headings Each generated id and its heading.
     * @param \MarkupCarve\Carve\Option\HeadingIds $mode
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     *
     * @return bool
     */
    private static function carries(array $headings, HeadingIds $mode, ?array $quotes): bool
    {
        foreach ($headings as [$id, $heading]) {
            $slug = Slug::of(PlainText::of($heading->children ?? [], quotes: $quotes), $mode);
            // C2-H-024: the slug, or the slug with a numeric suffix.
            $suffixed = str_starts_with($id, $slug . '-') && preg_match('/^[1-9][0-9]*$/D', substr($id, strlen($slug) + 1)) === 1;
            if ($id !== $slug && !$suffixed) {
                return false;
            }
        }

        return true;
    }
}
