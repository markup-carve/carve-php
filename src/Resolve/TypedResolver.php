<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineBuilder;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Utf8;
use function count;
use function strlen;

/**
 * Resolution of the typed parse while its inline content is still paired but open: footnote numbers, heading ids,
 * then link, image, cross-reference and abbreviation results. The readonly nodes close from the results.
 *
 * @internal
 */
final class TypedResolver
{
    /**
     * @var int
     */
    private const MIN_EXPANSION_BUDGET = 1000000;

    /**
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * Notes in number order: a footnote definition, or the inline footnote itself (C2-H-087).
     *
     * @var list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    private array $notes = [];

    /**
     * The number of each footnote definition, by object id.
     *
     * @var array<int, int>
     */
    private array $footnoteNumber = [];

    /**
     * The contents of each footnote definition, by object id.
     *
     * @var array<int, list<\MarkupCarve\Carve\Resolve\TypedContent>>
     */
    private array $noteContents = [];

    /**
     * The scope of each inline footnote, for the references inside it.
     *
     * @var array<int, \MarkupCarve\Carve\Resolve\TypedDefinitions>
     */
    private array $scopes = [];

    /**
     * @var array<string, string>
     */
    private array $headingKeys = [];

    /**
     * @var array<string, string>
     */
    private array $xrefIds = [];

    /**
     * @var array<string, string>
     */
    private array $plainKeys = [];

    /**
     * @var array<int, list<\MarkupCarve\Carve\Resolve\TypedContent>>
     */
    private array $byOwner = [];

    /**
     * @var array<int, list<\MarkupCarve\Carve\Inline\InlineBuilder>>
     */
    private array $innerNotes = [];

    /**
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $leaves
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $definitions
     * @param \MarkupCarve\Carve\Option\HeadingIds $headingIds
     * @param int $sourceLength
     * @param array<string, string> $symbols
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes The quote glyphs of the render the
     *   parse runs in: heading ids and keys are made from the plain text that render writes (C2-H-143).
     */
    public function __construct(
        private TypedLeafFactory $leaves,
        private TypedDefinitions $definitions,
        private HeadingIds $headingIds,
        private int $sourceLength,
        private array $symbols = [],
        private ?array $quotes = null,
    ) {
    }

    public function resolve(TypedFrameBuilder $root): void
    {
        $collector = new TypedContentCollector($this->leaves, $this->definitions);
        $body = [];
        $all = [];
        $bodyBlocks = [];
        $children = $root->children;
        $root->children = [];
        foreach (array_keys($children) as $at) {
            $child = $children[$at];
            unset($children[$at]);
            $contents = $collector->collect($child);
            $root->children[] = $child;
            array_push($all, ...$contents);
            // C2-H-087: a top-level definition is no body; one inside an expanded include is.
            if ($child instanceof TypedFrameBuilder && $child->kind === Frame::FOOTNOTE) {
                continue;
            }
            array_push($body, ...$contents);
            $bodyBlocks[] = $child;
        }
        $this->taken = $collector->taken;
        $this->byOwner = $collector->byOwner;
        $this->innerNotes = $collector->innerNotes;
        $this->noteContents = $collector->byFootnote;
        // Included definitions are collected with their host block. Their contents
        // still wait until a body reference reaches the definition (C2-H-087).
        $definitionContents = [];
        foreach ($this->noteContents as $contents) {
            foreach ($contents as $content) {
                $definitionContents[spl_object_id($content)] = true;
            }
        }
        $this->numberFootnotes(array_values(array_filter(
            $body,
            static fn (TypedContent $content): bool => !isset($definitionContents[spl_object_id($content)]),
        )));
        $ranges = [$body];
        foreach ($this->notes as $note) {
            if ($note instanceof TypedFrameBuilder) {
                $ranges[] = $this->noteContents[spl_object_id($note)] ?? [];
            }
        }
        foreach ($ranges as $contents) {
            $this->headingIdsIn($contents);
        }
        foreach ($ranges as $contents) {
            $this->collectHeadings($contents);
        }
        if ($collector->numbered) {
            $captions = new TypedCaptions($this->byOwner, $this->symbols);
            $captions->number($bodyBlocks, $this->noteBlocksInOrder());
            $this->xrefIds += $captions->xrefIds;
        }
        foreach ($all as $content) {
            $this->references($content->refs, $content->scope ?? $this->definitions);
        }
        if ($this->definitions->hasAbbreviations()) {
            $budget = max(self::MIN_EXPANSION_BUDGET, min($this->sourceLength, intdiv(PHP_INT_MAX, 8)) * 8);
            foreach ($all as $content) {
                $this->limitExpansions($content->refs, $budget);
            }
        }
    }

    /**
     * The expansions a parse may copy into its tree, in document order, about eight bytes per source byte.
     *
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder> $nodes
     * @param int $budget
     */
    private function limitExpansions(array $nodes, int &$budget): void
    {
        foreach ($nodes as $node) {
            $expansion = $node->text;
            if ($node->kind === NodeType::Abbreviation && $expansion !== null) {
                if (strlen($expansion) > $budget) {
                    $node->text = null;
                } else {
                    $budget -= strlen($expansion);
                }
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    private function noteBlocksInOrder(): array
    {
        $blocks = [];
        foreach ($this->notes as $note) {
            if ($note instanceof TypedFrameBuilder) {
                $blocks[] = $note;
            }
        }

        return $blocks;
    }

    /**
     * C2-H-087: references of the body first, in document order, then those inside the notes, note by note in
     * number order. An inline footnote's own content waits for its turn as a note.
     *
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $body
     */
    private function numberFootnotes(array $body): void
    {
        foreach ($body as $content) {
            $this->noteRefs($content->notes, $content->scope ?? $this->definitions);
        }
        // The queue grows while it is read: a note can reference a later note.
        for ($at = 0; isset($this->notes[$at]); $at++) {
            $note = $this->notes[$at];
            if ($note instanceof InlineBuilder) {
                $this->noteRefs($this->innerNotes[spl_object_id($note)] ?? [], $this->scopes[spl_object_id($note)]);

                continue;
            }
            foreach ($this->noteContents[spl_object_id($note)] ?? [] as $content) {
                $this->noteRefs($content->notes, $content->scope ?? $this->definitions);
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder> $nodes
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $scope The definitions the references resolve against.
     */
    private function noteRefs(array $nodes, TypedDefinitions $scope): void
    {
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::InlineFootnote) {
                $this->notes[] = $node;
                $this->scopes[spl_object_id($node)] = $scope;
                $node->number = count($this->notes);

                continue;
            }
            $key = $node->key;
            $definition = $key === null ? null : $scope->footnote($key);
            if ($definition !== null) {
                $id = spl_object_id($definition);
                if (!isset($this->footnoteNumber[$id])) {
                    $this->notes[] = $definition;
                    $this->footnoteNumber[$id] = count($this->notes);
                }
                $node->number = $this->footnoteNumber[$id];
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $contents
     */
    private function headingIdsIn(array $contents): void
    {
        if ($this->headingIds === HeadingIds::Off) {
            return;
        }
        foreach ($contents as $content) {
            $heading = $content->heading();
            if ($heading === null || $heading->authoredId() !== null) {
                continue;
            }
            $slug = Slug::of($this->plain($content->nodes), $this->headingIds);
            $next = $this->suffix[$slug] ?? 2;
            $id = $slug;
            while (isset($this->taken[$id])) {
                $id = $slug . '-' . $next++;
            }
            $this->suffix[$slug] = $next;
            $this->taken[$id] = true;
            $heading->generatedId = $id;
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $contents
     */
    private function collectHeadings(array $contents): void
    {
        foreach ($contents as $content) {
            $heading = $content->heading();
            $authored = $heading?->authoredId();
            $id = $authored === null ? $heading?->generatedId : Utf8::repairIfNeeded($authored);
            if ($id === null) {
                continue;
            }
            $plain = Resolver::nfc(Chars::fold($this->plain($content->nodes)));
            if ($plain !== '') {
                $this->headingKeys[$plain] ??= $id;
            }
            $this->xrefIds[Resolver::nfc($id)] ??= $id;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder> $nodes
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $scope
     */
    private function references(array $nodes, TypedDefinitions $scope): void
    {
        foreach ($nodes as $node) {
            $key = $node->key;
            if ($key === null) {
                continue;
            }
            match ($node->kind) {
                NodeType::Link, NodeType::Image => $this->linkReference($node, $key, $scope),
                NodeType::Xref => $this->xref($node, $key),
                default => $this->abbreviation($node, $key, $scope),
            };
        }
    }

    /**
     * C2-I-081 to C2-I-084: link definitions first, then the headings for a link.
     */
    private function linkReference(InlineBuilder $node, string $key, TypedDefinitions $scope): void
    {
        if ($node->namespace !== 'link') {
            return;
        }
        $definition = $scope->link($key);
        // C2-A-115, C2-A-135: the target (an image's source) and tooltip of a reference use are result fields.
        $node->href = $definition?->href;
        $node->tooltip = $definition?->tooltip;
        if ($definition !== null || $node->kind === NodeType::Image || $node->refForm === 'shortcut' || $this->headingKeys === []) {
            return;
        }
        $plain = $this->plainKeys[$key] ??= Resolver::nfc(Chars::fold($this->plain(
            InlineRunner::builders($key, [0, strlen($key)], new InlineContext()),
        )));
        if ($plain !== '' && isset($this->headingKeys[$plain])) {
            $node->href = '#' . $this->headingKeys[$plain];
        }
    }

    private function xref(InlineBuilder $node, string $key): void
    {
        $target = $this->xrefIds[Resolver::nfc($key)] ?? null;
        $node->href = $target === null ? null : '#' . $target;
    }

    private function abbreviation(InlineBuilder $node, string $key, TypedDefinitions $scope): void
    {
        $node->text = $scope->abbreviation($key)?->expansion;
    }

    /**
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function plain(array $nodes): string
    {
        return $this->quotes === null
            ? PlainText::of($nodes)
            : PlainText::withTextTypography(true, $this->quotes, static fn (): string => PlainText::of($nodes));
    }
}
