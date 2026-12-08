<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Utf8;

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
     * @var list<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Block\TypedFrameBuilder>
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
     * @var array<int, list<\MarkupCarve\Carve\Node>>
     */
    private array $innerNotes = [];

    /**
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $leaves
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $definitions
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds $headingIds
     * @param int $sourceLength
     * @param array<string, string> $symbols
     */
    public function __construct(
        private TypedLeafFactory $leaves,
        private TypedDefinitions $definitions,
        private HeadingIds $headingIds,
        private int $sourceLength,
        private array $symbols = [],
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
        $this->numberFootnotes($body);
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
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $budget
     */
    private function limitExpansions(array $nodes, int &$budget): void
    {
        foreach ($nodes as $node) {
            $expansion = $node->f['expansion'] ?? null;
            if ($node->kind === NodeType::Abbreviation && is_string($expansion)) {
                if (strlen($expansion) > $budget) {
                    unset($node->f['expansion']);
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
            if ($note instanceof Node) {
                $this->noteRefs($this->innerNotes[spl_object_id($note)] ?? [], $this->scopes[spl_object_id($note)]);

                continue;
            }
            foreach ($this->noteContents[spl_object_id($note)] ?? [] as $content) {
                $this->noteRefs($content->notes, $content->scope ?? $this->definitions);
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $scope The definitions the references resolve against.
     */
    private function noteRefs(array $nodes, TypedDefinitions $scope): void
    {
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::InlineFootnote) {
                $this->notes[] = $node;
                $this->scopes[spl_object_id($node)] = $scope;
                $node->f['number'] = count($this->notes);

                continue;
            }
            $key = $node->f['key'] ?? null;
            $definition = is_string($key) ? $scope->footnote($key) : null;
            if ($definition !== null) {
                $id = spl_object_id($definition);
                if (!isset($this->footnoteNumber[$id])) {
                    $this->notes[] = $definition;
                    $this->footnoteNumber[$id] = count($this->notes);
                }
                $node->f['number'] = $this->footnoteNumber[$id];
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
            $slug = Slug::of(PlainText::of($content->nodes), $this->headingIds);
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
            $plain = Resolver::nfc(Chars::fold(PlainText::of($content->nodes)));
            if ($plain !== '') {
                $this->headingKeys[$plain] ??= $id;
            }
            $this->xrefIds[Resolver::nfc($id)] ??= $id;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $scope
     */
    private function references(array $nodes, TypedDefinitions $scope): void
    {
        foreach ($nodes as $node) {
            $key = $node->f['key'] ?? null;
            if (!is_string($key)) {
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
    private function linkReference(Node $node, string $key, TypedDefinitions $scope): void
    {
        if (($node->f['namespace'] ?? null) !== 'link') {
            return;
        }
        $field = $node->kind === NodeType::Image ? 'src' : 'href';
        // C2-A-115, C2-A-135: the tooltip of a reference use is a result field, copied from its definition.
        unset($node->f[$field], $node->f['tooltip']);
        $definition = $scope->link($key);
        if ($definition !== null) {
            $node->f[$field] = $definition->href;
            if ($definition->tooltip !== null) {
                $node->f['tooltip'] = $definition->tooltip;
            }

            return;
        }
        if ($node->kind === NodeType::Image || ($node->f['refForm'] ?? null) === 'shortcut' || $this->headingKeys === []) {
            return;
        }
        $plain = $this->plainKeys[$key] ??= Resolver::nfc(Chars::fold(PlainText::of(
            InlineRunner::parse($key, [0, strlen($key)], new InlineContext()),
        )));
        if ($plain !== '' && isset($this->headingKeys[$plain])) {
            $node->f['href'] = '#' . $this->headingKeys[$plain];
        }
    }

    private function xref(Node $node, string $key): void
    {
        unset($node->f['href']);
        $target = $this->xrefIds[Resolver::nfc($key)] ?? null;
        if ($target !== null) {
            $node->f['href'] = '#' . $target;
        }
    }

    private function abbreviation(Node $node, string $key, TypedDefinitions $scope): void
    {
        unset($node->f['expansion']);
        $definition = $scope->abbreviation($key);
        if ($definition !== null) {
            $node->f['expansion'] = $definition->expansion;
        }
    }
}
