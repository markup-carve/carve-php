<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * ExportHeadingIds for a readonly tree (C2-H-022, C2-H-131): the `headingIds` value an export resolves it with, so a
 * reference resolves where its HTML resolves it.
 *
 * @internal
 */
final class TypedExportHeadingIds
{
    /**
     * @var array<\MarkupCarve\Carve\Generated\Option\HeadingIds>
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
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes The quote glyphs of smart typography.
     */
    public function __construct(private ?array $quotes)
    {
    }

    /**
     * A resolved tree keeps the ids it holds; one with snippet uses regenerates them under the value its ids carry,
     * and a tree that was never resolved takes keep-case.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc The tree before snippet expansion.
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds|null $resolved The value its parse resolved it with.
     *
     * @return \MarkupCarve\Carve\Generated\Option\HeadingIds|null Null keeps the heading ids the tree holds.
     */
    public function of(Document $doc, ?HeadingIds $resolved): ?HeadingIds
    {
        if (!in_array(DocumentStage::ReferenceResolution, $doc->stages ?? [], true)) {
            return HeadingIds::KeepCase;
        }
        $snippetUses = false;
        $headings = [];
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof SnippetUse) {
                $snippetUses = true;
            } elseif ($node instanceof Heading && $node->attrs?->id === null) {
                $headings[] = $node;
            }
        }
        if (!$snippetUses) {
            return null;
        }

        return $headings === [] ? HeadingIds::KeepCase : $this->carried($headings, $resolved);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Generated\Heading> $headings The headings without an authored id.
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds|null $resolved
     */
    private function carried(array $headings, ?HeadingIds $resolved): HeadingIds
    {
        $generated = array_values(array_filter($headings, static fn (Heading $heading): bool => $heading->generatedId !== null));
        if ($generated === []) {
            return HeadingIds::Off;
        }
        // A tree edited after its resolve may no longer carry the value it was resolved with.
        if ($resolved !== null && $resolved !== HeadingIds::Off && $this->carries($generated, $resolved)) {
            return $resolved;
        }
        foreach (self::SLUG_MODES as $mode) {
            if ($this->carries($generated, $mode)) {
                return $mode;
            }
        }

        return HeadingIds::KeepCase;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Generated\Heading> $headings Headings with a generated id.
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds $mode
     */
    private function carries(array $headings, HeadingIds $mode): bool
    {
        $plain = new TypedPlainText(false, $this->quotes);
        foreach ($headings as $heading) {
            $id = (string)$heading->generatedId;
            $slug = Slug::of($plain->of($heading->children), $mode);
            // C2-H-024: the slug, or the slug with a numeric suffix.
            $suffixed = str_starts_with($id, $slug . '-') && preg_match('/^[1-9][0-9]*$/D', substr($id, strlen($slug) + 1)) === 1;
            if ($id !== $slug && !$suffixed) {
                return false;
            }
        }

        return true;
    }
}
