<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;
use WeakMap;

/**
 * The generated heading ids of one render. The engine resolves the ids again on the expanded copies of snippet uses
 * (C2-H-022 to C2-H-024, C2-N-090), so where a heading holds a use, it and any later heading whose slug that takes or
 * frees get an id other than the one the parse gave, and the references to headings resolve against these (C2-I-084).
 *
 * @internal
 */
final class TypedHeadingIds
{
    use TypedChildren;

    /**
     * Set only when a heading holds a use.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Heading, string>|null
     */
    private ?WeakMap $ids = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $headings = [];

    /**
     * The expanded text of each heading that holds a use, by its place in `$headings`.
     *
     * @var array<int, string>
     */
    private array $texts = [];

    /**
     * The authored ids of the document.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * The references the parse resolved to no target, or to one that may be a heading's id.
     *
     * @var list<\MarkupCarve\Carve\Ast\Node\Link>
     */
    private array $references = [];

    /**
     * The headings of each note definition, by its object id: the notes come after the body, in number order (C2-H-087).
     *
     * @var array<int, list<\MarkupCarve\Carve\Ast\Node\Heading>>
     */
    private array $noteHeadings = [];

    /**
     * A cross-reference or a note definition: their targets and order come from the ids of the parse.
     */
    private bool $refused = false;

    private ?TypedResolution $resolution = null;

    public function generated(Heading $heading): ?string
    {
        if ($this->resolution !== null) {
            return $this->resolution->headingId($heading);
        }

        return $this->ids === null ? $heading->generatedId : $this->ids[$heading] ?? $heading->generatedId;
    }

    /**
     * The ids of a view a document transform changed, which TypedViewResolver derived again.
     */
    public function resolvedBy(TypedResolution $resolution): void
    {
        $this->resolution = $resolution;
    }

    /**
     * Derives the ids again in document order when a heading holds a use, then the references to headings.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Html\Typed\TypedSnippets $snippets
     * @param \MarkupCarve\Carve\Html\Typed\TypedFileScopes $files
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution $resolution Takes what the references resolve to.
     * @param \Closure(): \MarkupCarve\Carve\Html\Typed\TypedNotes $notes
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function derive(
        Document $doc,
        Options $o,
        TypedSnippets $snippets,
        TypedFileScopes $files,
        TypedResolution $resolution,
        Closure $notes,
    ): void {
        if (!$snippets->retitles()) {
            return;
        }
        $generates = $o->headingIds !== HeadingIds::Off;
        // Ids and keys are made of the glyphs, also where the render writes the source of a mark.
        $text = new TypedPlainText(false, $o->textQuotes(), resolution: $resolution);
        $text->useText = static fn (SnippetUse $use): string => $snippets->text($use, $text->of(...));
        try {
            $this->scan($doc->children);
            // Without generated ids the targets of cross-references and the numbers of notes stay those of the parse.
            if ($this->refused && $generates) {
                throw new UnsupportedNode();
            }
            $snippets->admitHeadings();
            if ($generates) {
                $this->generate($o->headingIds, $snippets, $text);
            } elseif ($this->noteHeadings !== [] && $this->references !== []) {
                foreach ($notes()->notes as $note) {
                    array_push($this->headings, ...$this->noteHeadings[spl_object_id($note)] ?? []);
                }
            }
            $this->resolveReferences($doc, $o, $snippets, $text, $files, $resolution);
        } finally {
            // The closure holds `$text` itself, a cycle that would keep the document.
            $text->useText = null;
            // The renderer stands in cycles, which would keep these after the render.
            $this->headings = [];
            $this->noteHeadings = [];
            $this->references = [];
            $this->texts = [];
        }
    }

    private function generate(HeadingIds $mode, TypedSnippets $snippets, TypedPlainText $text): void
    {
        $this->ids = new WeakMap();
        $suffix = [];
        foreach ($this->headings as $at => $heading) {
            if ($heading->attrs?->id !== null) {
                continue;
            }
            if ($snippets->retitled($heading)) {
                $this->texts[$at] = $text->of($heading->children);
                $slug = Slug::of($this->texts[$at], $mode);
            } else {
                $slug = $this->parsedSlug($heading) ?? Slug::of($text->of($heading->children), $mode);
            }
            $next = $suffix[$slug] ?? 2;
            $id = $slug;
            while (isset($this->taken[$id])) {
                $id = $slug . '-' . $next++;
            }
            $suffix[$slug] = $next;
            $this->taken[$id] = true;
            $this->ids[$heading] = $id;
        }
    }

    /**
     * The slug the parse gave the id of a heading without a use, or null where the id may end in the number of a
     * duplicate (C2-H-024).
     */
    private function parsedSlug(Heading $heading): ?string
    {
        $id = $heading->generatedId;

        return $id === null || ctype_digit(substr($id, -1)) ? null : $id;
    }

    /**
     * Resolves the references that no definition resolves.
     */
    private function resolveReferences(
        Document $doc,
        Options $o,
        TypedSnippets $snippets,
        TypedPlainText $text,
        TypedFileScopes $files,
        TypedResolution $resolution,
    ): void {
        $references = array_filter(
            $this->references,
            static fn (Link $link): bool => $link->href === null || $files->of($link)->link((string)$link->key) === null,
        );
        if ($references === []) {
            return;
        }
        $ids = [];
        foreach ($this->headings as $at => $heading) {
            $ids[$at] = $heading->attrs->id ?? $this->ids[$heading] ?? null;
            if ($ids[$at] !== null && $snippets->retitled($heading)) {
                $this->texts[$at] ??= $text->of($heading->children);
            }
        }
        $keyTexts = TypedSources::origin($doc)->keyTexts ?? [];
        $targets = new TypedHeadingReferences($this->headings, $ids, $this->texts, $text, $keyTexts, $o->textQuotes());
        $resolution->headingReferences = $targets->changed($references);
    }

    /**
     * Whether a link reference may resolve to a heading, or did so in the parse: a definition's destination may be a
     * fragment too, which resolveReferences() tells apart.
     */
    private function mayNameHeading(Link $link): bool
    {
        return $link->key !== null && $link->namespace === TypedReference::NAMESPACE && $link->refForm !== RefForm::Shortcut
            && ($link->href === null || str_starts_with($link->href, '#'));
    }

    /**
     * Collects the headings and the references to them in document order and the authored ids of every node, as the parse reserved them.
     *
     * @param array<object> $nodes
     */
    private function scan(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Text && $node->attrs === null) {
                continue;
            }
            if ($node instanceof SnippetUse || $node instanceof SnippetDefinition) {
                // C2-N-092: a copy carries no authored id, and the render resolves no id in a definition.
                continue;
            }
            try {
                [$attrs, $children] = $this->childrenOf($node);
            } catch (UnsupportedNode $refused) {
                [$attrs, $children] = $this->unclaimedChildren($node, $refused);
            }
            if ($node instanceof Heading) {
                $this->headings[] = $node;
            } elseif ($node instanceof Link) {
                if ($this->mayNameHeading($node)) {
                    $this->references[] = $node;
                }
            } elseif ($node instanceof Xref || $node instanceof Footnote) {
                $this->refused = true;
            }
            if ($attrs?->id !== null && !$node instanceof IncludeNode) {
                $this->taken[$attrs->id] = true;
            }
            if ($node instanceof Table) {
                $this->scan($node->columns);
            }
            if ($node instanceof Footnote) {
                $outer = $this->headings;
                $this->headings = [];
                $this->scan($children);
                if ($this->headings !== []) {
                    $this->noteHeadings[spl_object_id($node)] = $this->headings;
                }
                $this->headings = $outer;
            } elseif ($children !== []) {
                $this->scan($children);
            }
        }
    }
}
