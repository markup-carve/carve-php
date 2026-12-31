<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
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
     * The expanded text of each heading that generate() gave an id, by its place in `$headings`.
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
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function derive(
        Document $doc,
        Options $o,
        TypedSnippets $snippets,
        TypedFileScopes $files,
        TypedResolution $resolution,
    ): void {
        if (!$snippets->retitles()) {
            return;
        }
        $this->scan($doc->children);
        if ($this->refused && ($o->headingIds !== HeadingIds::Off || $this->references !== [])) {
            throw new UnsupportedNode();
        }
        // Ids and keys are made of the glyphs, also where the render writes the source of a mark.
        $text = new TypedPlainText(false, $o->textQuotes(), resolution: $resolution);
        $text->useText = static fn (SnippetUse $use): string => $snippets->text($use, $text->of(...));
        try {
            if ($o->headingIds === HeadingIds::Off) {
                // No id is derived; the uses still write their copies in the heading.
                $snippets->admitHeadings();
            } else {
                $this->generate($o->headingIds, $snippets, $text);
            }
            $this->resolveReferences($o, $text, $files, $resolution);
        } finally {
            // The closure holds `$text` itself, a cycle that would keep the document.
            $text->useText = null;
        }
    }

    private function generate(HeadingIds $mode, TypedSnippets $snippets, TypedPlainText $text): void
    {
        $this->ids = new WeakMap();
        $suffix = [];
        foreach ($this->headings as $at => $heading) {
            $snippets->admitIn($heading);
            if ($heading->attrs?->id !== null) {
                continue;
            }
            $this->texts[$at] = $text->of($heading->children);
            $slug = Slug::of($this->texts[$at], $mode);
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
     * C2-I-081, C2-I-084: a reference that no definition resolves links to the first heading with an id whose expanded
     * text is the text of its key.
     */
    private function resolveReferences(Options $o, TypedPlainText $text, TypedFileScopes $files, TypedResolution $resolution): void
    {
        $references = array_filter(
            $this->references,
            static fn (Link $link): bool => $link->href === null || $files->of($link)->link((string)$link->key) === null,
        );
        if ($references === []) {
            return;
        }
        $targets = [];
        foreach ($this->headings as $at => $heading) {
            $id = $heading->attrs->id ?? $this->ids[$heading] ?? null;
            $plain = $id === null ? '' : Resolver::nfc(Chars::fold($this->texts[$at] ?? $text->of($heading->children)));
            if ($plain !== '') {
                $targets[$plain] ??= '#' . $id;
            }
        }
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string|false> $destinations */
        $destinations = new WeakMap();
        $byKey = [];
        foreach ($references as $link) {
            $key = (string)$link->key;
            $destinations[$link] = $byKey[$key] ??= $targets[$this->keyText($key, $o)] ?? false;
        }
        $resolution->headingReferences = $destinations;
    }

    /**
     * C2-I-084: the folded plain text of a key read as inline content.
     */
    private function keyText(string $key, Options $o): string
    {
        // Letters, digits, single spaces and single dots between them hold no markup, and most keys are such words.
        if (preg_match('/\A[A-Za-z0-9]+(?:[ .][A-Za-z0-9]+)*\z/', $key) === 1) {
            return $key;
        }

        return Resolver::nfc(Chars::fold(PlainText::of(
            InlineRunner::parse($key, [0, strlen($key)], new InlineContext()),
            quotes: $o->textQuotes(),
        )));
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
            $this->scan($children);
        }
    }
}
