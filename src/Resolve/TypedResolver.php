<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;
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
     * Notes in number order: a footnote key, or the inline footnote itself (C2-H-087).
     *
     * @var list<\MarkupCarve\Carve\Node|string>
     */
    private array $notes = [];

    /**
     * @var array<string, int>
     */
    private array $footnoteNumber = [];

    /**
     * @var array<string, list<\MarkupCarve\Carve\Resolve\TypedContent>>
     */
    private array $noteContents = [];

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
     * @var array<string, \MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    private array $noteBlocks = [];

    /**
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $leaves
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $definitions
     * @param string $headingIds
     * @param int $sourceLength
     * @param array<string, string> $symbols
     */
    public function __construct(
        private TypedLeafFactory $leaves,
        private TypedDefinitions $definitions,
        private string $headingIds,
        private int $sourceLength,
        private array $symbols = [],
    ) {
    }

    public function resolve(TypedFrameBuilder $root): void
    {
        $collector = new TypedContentCollector($this->leaves);
        $body = [];
        $all = [];
        $bodyBlocks = [];
        foreach ($root->children as $child) {
            $contents = $collector->collect($child);
            array_push($all, ...$contents);
            if ($child instanceof TypedFrameBuilder && $child->frame->kind === Frame::FOOTNOTE) {
                $key = Utf8::repairIfNeeded($child->frame->value);
                if ($this->definitions->footnote($key) === $child) {
                    $this->noteContents[$key] = $contents;
                    $this->noteBlocks[$key] = $child;
                }

                continue;
            }
            array_push($body, ...$contents);
            $bodyBlocks[] = $child;
        }
        $this->taken = $collector->taken;
        $this->byOwner = $collector->byOwner;
        $this->numberFootnotes($body);
        $ranges = [$body];
        foreach ($this->notes as $note) {
            if (is_string($note)) {
                $ranges[] = $this->noteContents[$note];
            }
        }
        foreach ($ranges as $contents) {
            $this->headingIdsIn($contents);
        }
        foreach ($ranges as $contents) {
            $this->collectHeadings($contents);
        }
        $captions = new TypedCaptions($this->byOwner, $this->symbols);
        $captions->number($bodyBlocks, $this->noteBlocksInOrder());
        $this->xrefIds += $captions->xrefIds;
        foreach ($all as $content) {
            $this->references($content->nodes);
        }
        if ($this->definitions->hasAbbreviations()) {
            $budget = max(self::MIN_EXPANSION_BUDGET, min($this->sourceLength, intdiv(PHP_INT_MAX, 8)) * 8);
            foreach ($all as $content) {
                $this->limitExpansions($content->nodes, $budget);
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
            if ($node->type === NodeType::Abbreviation->value && is_string($expansion)) {
                if (strlen($expansion) > $budget) {
                    unset($node->f['expansion']);
                } else {
                    $budget -= strlen($expansion);
                }
            }
            if ($node->children !== null) {
                $this->limitExpansions($node->children, $budget);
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
            if (is_string($note)) {
                $blocks[] = $this->noteBlocks[$note];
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
            $this->noteRefs($content->nodes);
        }
        // The queue grows while it is read: a note can reference a later note.
        for ($at = 0; isset($this->notes[$at]); $at++) {
            $note = $this->notes[$at];
            if ($note instanceof Node) {
                $this->noteRefs($note->children ?? []);

                continue;
            }
            foreach ($this->noteContents[$note] as $content) {
                $this->noteRefs($content->nodes);
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private function noteRefs(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node->type === NodeType::InlineFootnote->value) {
                $this->notes[] = $node;
                $node->f['number'] = count($this->notes);

                continue;
            }
            $key = $node->f['key'] ?? null;
            if ($node->type === NodeType::FootnoteRef->value && is_string($key) && isset($this->noteContents[$key])) {
                if (!isset($this->footnoteNumber[$key])) {
                    $this->notes[] = $key;
                    $this->footnoteNumber[$key] = count($this->notes);
                }
                $node->f['number'] = $this->footnoteNumber[$key];

                continue;
            }
            if ($node->children !== null) {
                $this->noteRefs($node->children);
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $contents
     */
    private function headingIdsIn(array $contents): void
    {
        if ($this->headingIds === 'off') {
            return;
        }
        foreach ($contents as $content) {
            $heading = $content->heading();
            if ($heading === null || $heading->frame->attrs?->id !== null) {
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
            $authored = $heading?->frame->attrs?->id;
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
     */
    private function references(array $nodes): void
    {
        foreach ($nodes as $node) {
            $key = $node->f['key'] ?? null;
            if (is_string($key)) {
                match (NodeType::tryFrom($node->type)) {
                    NodeType::Link, NodeType::Image => $this->linkReference($node, $key),
                    NodeType::Xref => $this->xref($node, $key),
                    NodeType::Abbreviation => $this->abbreviation($node, $key),
                    default => null,
                };
            }
            if ($node->children !== null) {
                $this->references($node->children);
            }
        }
    }

    /**
     * C2-I-081 to C2-I-084: link definitions first, then the headings for a link.
     */
    private function linkReference(Node $node, string $key): void
    {
        if (($node->f['namespace'] ?? null) !== 'link') {
            return;
        }
        $field = $node->type === NodeType::Image->value ? 'src' : 'href';
        // C2-A-115, C2-A-135: the tooltip of a reference use is a result field, copied from its definition.
        unset($node->f[$field], $node->f['tooltip']);
        $definition = $this->definitions->link($key);
        if ($definition !== null) {
            $node->f[$field] = $definition->href;
            if ($definition->tooltip !== null) {
                $node->f['tooltip'] = $definition->tooltip;
            }

            return;
        }
        if ($node->type === NodeType::Image->value || ($node->f['refForm'] ?? null) === 'shortcut' || $this->headingKeys === []) {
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

    private function abbreviation(Node $node, string $key): void
    {
        unset($node->f['expansion']);
        $definition = $this->definitions->abbreviation($key);
        if ($definition !== null) {
            $node->f['expansion'] = $definition->expansion;
        }
    }
}
