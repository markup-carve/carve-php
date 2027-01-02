<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\RenderLog;

/**
 * The document level of a readonly render: its blocks with the sections headings open (C2-H-001, C2-H-026, C2-H-027),
 * the abbreviation templates of `roundtrip` (C2-H-178) and the notes after the blocks or where a directive places them
 * (C2-H-093).
 *
 * @internal
 */
final class TypedDocumentWriter
{
    public function __construct(
        private readonly TypedHtmlRenderer $r,
        private readonly TypedInlineRenderer $inline,
        private readonly AttrWriter $aw,
        private readonly TypedCarriers $carriers,
        private readonly RenderLog $log,
    ) {
    }

    public function write(Document $doc): string
    {
        [$definitions, $placing] = $this->facts($doc);
        $templates = $this->metadataTemplates($doc);
        $snippets = $this->snippetTemplates($doc);
        $out = [];
        $open = [];
        foreach ($this->flow($doc) as $child) {
            if ($snippets?->take($child, count($open), $out, $templates) === true) {
                continue;
            }
            if ($templates?->take($child, count($open), $out) === true) {
                continue;
            }
            if ($child instanceof Heading && $this->opensSection($child)) {
                $this->section($child, $open, $out);

                continue;
            }
            if ($child === $placing) {
                array_push($out, ...(new TypedNoteRenderer($this->r, $this->inline, $this->aw))->place($child, count($open)));

                continue;
            }
            // No sibling's layout depends on a paragraph a profile empties here (C2-H-019).
            $this->r->documentParagraph = $child instanceof Paragraph ? $child : null;
            try {
                $html = $this->r->block($child, count($open));
            } finally {
                $this->r->documentParagraph = null;
            }
            if ($html !== null) {
                $out[] = $html;
            }
        }
        $templates?->flush(count($open), $out);
        $snippets?->flush(count($open), $out);
        while ($open !== []) {
            array_pop($open);
            $out[] = $this->r->pad(count($open)) . '</section>';
        }
        $section = $placing === null ? $this->notesSection($doc, $definitions) : null;
        if ($section !== null) {
            $out[] = $section;
        }
        $this->log->releaseAll();

        return implode("\n", $out);
    }

    /**
     * C2-H-187: a template is read only in the flow of the document, so the snippet definitions of an include in a
     * container follow the outermost block, where `flatten` writes them too (C2-T-047).
     *
     * @return iterable<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function flow(Document $doc): iterable
    {
        $blocks = $this->r->expanded($doc->children);

        return $this->r->o->roundtrip && !$this->r->isFragment ? (new IncludedSnippets($doc, $this->r))->behind($blocks) : $blocks;
    }

    /**
     * Whether one of the document's blocks is a footnote definition, and the first `footnotes` directive among them, which
     * places the notes (C2-H-093).
     *
     * @return array{0: bool, 1: \MarkupCarve\Carve\Ast\Node\Directive|null}
     */
    private function facts(Document $doc): array
    {
        $definitions = false;
        // A profile that admits no part of the notes numbers none and places none (C2-H-165).
        $notes = $this->inline->profile?->notes !== false;
        foreach ($doc->children as $child) {
            $definitions = $definitions || ($notes && $child instanceof Footnote);
        }

        return [$definitions, $notes && !$this->r->isFragment ? (new FootnotesPlace())->in($doc->children) : null];
    }

    /**
     * C2-H-093: the notes after the document's blocks, where no directive placed them. A profile that admits no part
     * of the notes writes none (C2-H-165).
     */
    private function notesSection(Document $doc, bool $definitions): ?string
    {
        if ($this->r->isFragment || $this->inline->profile?->notes === false) {
            return null;
        }
        // A mark inside a definition no mark reaches still numbers its note (RenderState scans the whole tree).
        if ($definitions) {
            $this->inline->notes();
        }
        if ($this->inline->notes === null || $this->inline->notes->notes === []) {
            return null;
        }

        return (new TypedNoteRenderer($this->r, $this->inline, $this->aw))->section($this->inline->notes);
    }

    /**
     * C2-H-178 and C2-H-226. Only the document's own blocks contribute metadata.
     */
    private function metadataTemplates(Document $doc): ?TypedMetadataTemplates
    {
        if (!$this->r->o->roundtrip || $this->r->isFragment) {
            return null;
        }
        $own = [];
        foreach ($doc->children as $index => $child) {
            if ($child instanceof AbbreviationDef || $child instanceof Frontmatter) {
                $own[spl_object_id($child)] = $index;
            }
        }

        return $own === [] ? null : new TypedMetadataTemplates($own, $this->r, $this->inline, $this->log);
    }

    /**
     * C2-H-216: under `roundtrip` the templates of the snippet definitions among the document's blocks, its expanded
     * includes' too.
     */
    private function snippetTemplates(Document $doc): ?TypedSnippetTemplates
    {
        if (!$this->r->o->roundtrip || $this->r->isFragment) {
            return null;
        }
        $own = [];
        foreach ($doc->children as $child) {
            if ($child instanceof SnippetDefinition) {
                $own[spl_object_id($child)] = true;
            }
        }

        return new TypedSnippetTemplates($own, $this->r, $this->log);
    }

    /**
     * C2-H-026, C2-H-027: a heading closes the open sections of its level or below and opens its own.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Heading $heading
     * @param array<int> $open The levels of the open sections.
     * @param array<string> $out
     */
    private function section(Heading $heading, array &$open, array &$out): void
    {
        $level = $this->r->level($heading);
        while ($open !== [] && end($open) >= $level) {
            array_pop($open);
            $out[] = $this->r->pad(count($open)) . '</section>';
        }
        $out[] = $this->r->pad(count($open)) . '<section' . $this->carriers->section($heading) . '>';
        $open[] = $level;
        $previous = $this->log->currentTyped;
        $from = count($this->log->losses);
        $this->log->currentTyped = $heading;
        $out[] = $this->r->heading($heading, count($open), true);
        $this->log->currentTyped = $previous;
        if (count($this->log->losses) > $from + 1) {
            $this->log->attributesFirst($heading, $from);
        }
    }

    /**
     * C2-H-026: under `sections` a heading the profile does not degrade opens a section.
     */
    private function opensSection(Heading $heading): bool
    {
        return $this->r->o->sections && $this->inline->profile?->degrades($heading) !== true;
    }
}
