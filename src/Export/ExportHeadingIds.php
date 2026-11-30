<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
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
     * @var array<string>
     */
    private const SLUG_MODES = ['keep-case', 'lower', 'ascii', 'ascii-lower', 'ascii-strict', 'ascii-strict-lower'];

    /**
     * A resolved tree keeps the ids of its parse. Those ids predate snippet expansion, so a tree with snippet uses
     * regenerates them under the value it was resolved with while its ids still carry it; otherwise an id that fits
     * several values takes the first. A tree that was never resolved takes keep-case.
     *
     * @param \MarkupCarve\Carve\Node $document The tree before snippet expansion.
     * @param \MarkupCarve\Carve\Node|null $original The caller's tree `$document` was copied from.
     *
     * @return string
     */
    public static function of(Node $document, ?Node $original = null): string
    {
        $stages = $document->f['stages'] ?? null;
        if (!is_array($stages) || !in_array('referenceResolution', $stages, true)) {
            return 'keep-case';
        }
        // The parse already knows a tree without snippet uses, as the snippet expander reads it.
        if ($document->includeSources === [] && ($document->layout['parsedSnippetUse'] ?? true) === false) {
            return Resolver::PARSE_IDS;
        }
        $snippetUses = false;
        $headings = [];
        Exporter::eachNode($document, function (Node $node) use (&$snippetUses, &$headings): void {
            if ($node->type === 'snippet_use') {
                $snippetUses = true;
            } elseif ($node->type === 'heading') {
                $attrs = $node->f['attrs'] ?? null;
                if (!$attrs instanceof Attrs || $attrs->id === null) {
                    $headings[] = $node;
                }
            }
        });
        if (!$snippetUses) {
            return Resolver::PARSE_IDS;
        }

        return $headings === [] ? 'keep-case' : self::carriedMode($headings, Resolver::resolvedHeadingIds($original ?? $document));
    }

    /**
     * The `headingIds` value whose slugs the generated ids of `$headings` carry.
     *
     * @param array<\MarkupCarve\Carve\Node> $headings The headings without an authored id.
     * @param string|null $resolved The value the tree was resolved with, if known.
     *
     * @return string
     */
    private static function carriedMode(array $headings, ?string $resolved): string
    {
        $generated = [];
        foreach ($headings as $heading) {
            $id = $heading->f['generatedId'] ?? null;
            if (is_string($id)) {
                $generated[] = [$id, $heading];
            }
        }
        if ($generated === []) {
            return 'off';
        }
        // A tree edited after its resolve may no longer carry the value it was resolved with.
        if ($resolved !== null && $resolved !== 'off' && self::carries($generated, $resolved)) {
            return $resolved;
        }
        foreach (self::SLUG_MODES as $mode) {
            if (self::carries($generated, $mode)) {
                return $mode;
            }
        }

        return 'keep-case';
    }

    /**
     * @param array<array{0: string, 1: \MarkupCarve\Carve\Node}> $headings Each generated id and its heading.
     * @param string $mode
     *
     * @return bool
     */
    private static function carries(array $headings, string $mode): bool
    {
        foreach ($headings as [$id, $heading]) {
            $slug = Slug::of(PlainText::of($heading->children ?? []), $mode);
            // C2-H-024: the slug, or the slug with a numeric suffix.
            $suffixed = str_starts_with($id, $slug . '-') && preg_match('/^[1-9][0-9]*$/D', substr($id, strlen($slug) + 1)) === 1;
            if ($id !== $slug && !$suffixed) {
                return false;
            }
        }

        return true;
    }
}
