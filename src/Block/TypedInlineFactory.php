<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Inline\TypedInlineFreezer;
use MarkupCarve\Carve\Inline\TypedTexts;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\NulReplacer;
use MarkupCarve\Carve\Utf8;

/**
 * Finalizes inline frame content into generated readonly nodes.
 *
 * @internal
 */
final class TypedInlineFactory
{
    private InlineContext $context;

    /**
     * Contents paired ahead of closure, by spans and mode.
     *
     * @var array<string, list<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent>>
     */
    private array $paired = [];

    private TypedInlineFreezer $freezer;

    /**
     * Made at the first content that needs the scanner.
     */
    private ?TypedTexts $texts = null;

    /**
     * False in a parse with claim scope or byte repair, whose texts close through the freezer.
     */
    private bool $readonlyScan;

    /**
     * One repairer for the whole parse, so a string many nodes share is repaired once (C2-B-218).
     */
    private ?NulReplacer $repair;

    public function __construct(
        private string $source,
        private ?TypedPositions $positions,
        ?TypedFindings $findings = null,
        private ?LayoutFacts $layout = null,
        private ?OwnLines $ownLines = null,
    ) {
        $this->context = new InlineContext();
        $this->repair = str_contains($source, "\0") || !mb_check_encoding($source, 'UTF-8') ? new NulReplacer() : null;
        $this->freezer = new TypedInlineFreezer($positions, $findings, $layout);
        $this->readonlyScan = $this->repair === null && $positions?->scope === null;
    }

    /**
     * The inline pass supplies the generated children before this block subtree closes.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param string|null $generatedId
     *
     * @throws \LogicException
     */
    public function inlineParent(
        Frame $frame,
        array $children,
        ?string $generatedId = null,
    ): Paragraph|Heading|DefinitionTerm|SnippetDefinition|LeafExtension {
        return match ($frame->kind) {
            Frame::PARAGRAPH, Frame::ATTR_PARAGRAPH => new Paragraph(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
                role: $frame->role !== null && $this->holdsRole($children, $frame->role) ? ParagraphRole::from($frame->role) : null,
            ),
            Frame::HEADING => new Heading(
                children: $children,
                level: $frame->level,
                generatedId: $generatedId,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::TERM => new DefinitionTerm(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::SNIPPET_DEF => new SnippetDefinition(
                name: Utf8::repairIfNeeded($frame->value),
                children: $children,
                attrs: $this->snippetAttrs($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::LEAF_EXTENSION => new LeafExtension(
                name: Utf8::repairIfNeeded($frame->value),
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            default => throw new LogicException('Frame kind cannot close as a typed inline parent'),
        };
    }

    /**
     * C2-A-136, C2-B-157: one node of the role, then only the breaks and comments of comment-only lines.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param string $role
     */
    private function holdsRole(array $children, string $role): bool
    {
        if ($children === [] || $children[0]->type()->value !== $role) {
            return false;
        }
        foreach (array_slice($children, 1) as $child) {
            if (!$child instanceof SoftBreak && $child->type() !== NodeType::Comment) {
                return false;
            }
        }

        return true;
    }

    private function snippetAttrs(Frame $frame): ?SnippetDefinitionAttrs
    {
        $attrs = $frame->attrs;
        $closed = $attrs?->finishTyped();
        if ($closed === null || ($closed->classes === null && $closed->keyValues === null)) {
            return null;
        }

        return new SnippetDefinitionAttrs($closed->classes, $closed->keyValues);
    }

    public function withCaption(Node $target, Frame $caption, Frame $frame, bool $hardBreaks = false): Node
    {
        $start = $caption->spans[0] ?? null;
        if ($start === null) {
            throw new LogicException('Caption content is missing');
        }
        $paragraph = new Paragraph(
            children: $this->plainInline($caption->spans, $hardBreaks, Scanner::CAPTION),
            pos: $this->positions?->typedPosition($start, $caption->end),
        );
        $closed = new Caption(
            children: [$paragraph],
            pos: $this->position($caption),
        );
        $position = $this->positions?->typedPosition($frame->start, $caption->end);
        $this->layout?->extend($target->type(), $frame->start, $frame->end, $caption->end);
        $this->recordOwnStart($frame, $position);

        return match (true) {
            $target instanceof CodeBlock => $target->withCaption($closed)->withPos($position),
            $target instanceof BlockQuote => $target->withCaption($closed)->withPos($position),
            $target instanceof FigureGroup => $target->withCaption($closed)->withPos($position),
            $target instanceof IncludeNode => $target->withCaption($closed)->withPos($position),
            $target instanceof Paragraph => $target->withCaption($closed)->withPos($position),
            $target instanceof Table => $target->withCaption($closed)->withPos($position),
            default => throw new LogicException('Typed caption target is unsupported'),
        };
    }

    /**
     * The caption of `$caption` from its resolved content, without positions (C2-N-072).
     */
    public function captionCopy(Frame $caption, bool $hardBreaks): Caption
    {
        $mode = Scanner::CAPTION | ($hardBreaks ? Scanner::HARD_BREAKS : 0);
        $key = implode(',', $caption->spans) . ':' . $mode;
        $nodes = $this->paired[$key] ?? $this->parse($caption->spans, $mode);
        unset($this->paired[$key]);
        $paragraph = new Paragraph(children: $this->freezer->drainCopy($nodes));

        return (new CaptionCopy())->of(new Caption(children: [$paragraph]));
    }

    private function recordOwnStart(Frame $frame, ?Position $position): void
    {
        if ($this->ownLines === null || $this->positions === null || $position === null || $frame->own <= $frame->start) {
            return;
        }
        $own = $this->positions->typedPosition($frame->own, $frame->end);
        if ($own !== null) {
            $this->ownLines->record($position, $own);
        }
    }

    /**
     * The definitions of the whole document, known before any inline content closes (C2-I-001, C2-I-125).
     */
    public function useContext(InlineContext $context): void
    {
        $this->context = $context;
    }

    /**
     * Pairs one inline content on the scanner's builders and closes it to readonly nodes.
     *
     * @param array<int> $spans
     * @param bool $hardBreaks
     * @param int $mode Further Scanner mode bits (caption, line block, cell).
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function plainInline(array $spans, bool $hardBreaks = false, int $mode = 0): array
    {
        $mode |= $hardBreaks ? Scanner::HARD_BREAKS : 0;
        $key = implode(',', $spans) . ':' . $mode;
        $nodes = $this->paired[$key] ?? $this->parse($spans, $mode);
        unset($this->paired[$key]);

        return $this->freezer->drain($nodes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function drain(array &$nodes): array
    {
        return $this->freezer->drain($nodes);
    }

    /**
     * The readonly content of a one-span content that is a single run of plain text, as the scanner would give it;
     * null for any other content. Such a content holds nothing for resolution.
     *
     * @param array<int> $spans
     * @param int $mode Scanner mode bits.
     *
     * @return list<\MarkupCarve\Carve\Ast\Generated\Text>|null
     */
    public function plainText(array $spans, int $mode): ?array
    {
        if (count($spans) !== 2 || ($mode & Scanner::CELL) !== 0 || $this->repair !== null) {
            return null;
        }
        $value = $this->context->plainRun($this->source, $spans[0], $spans[1]);
        if ($value === null) {
            return null;
        }

        return $value === '' ? [] : [$this->freezer->plainText($value, $spans[0], $spans[0] + strlen($value))];
    }

    /**
     * Pairs a content ahead of its closure, so resolution can fill in its results first.
     *
     * @param array<int> $spans
     * @param int $mode Scanner mode bits.
     *
     * @return list<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function pair(array $spans, int $mode): array
    {
        $key = implode(',', $spans) . ':' . $mode;

        return $this->paired[$key] ??= $this->parse($spans, $mode);
    }

    /**
     * C2-B-218: like the generic pass, NUL and malformed UTF-8 are repaired before resolution reads keys and text.
     *
     * @param array<int> $spans
     * @param int $mode
     *
     * @return list<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function parse(array $spans, int $mode): array
    {
        if ($this->readonlyScan) {
            $this->texts ??= new TypedTexts($this->positions);

            return array_values(InlineRunner::parse($this->source, $spans, $this->context, 0, $mode, $this->texts));
        }
        $nodes = array_values(InlineRunner::parse($this->source, $spans, $this->context, 0, $mode));
        if ($this->repair !== null) {
            foreach ($nodes as $node) {
                $this->repair->repair($node);
            }
        }

        return $nodes;
    }

    private function attributes(Frame $frame): ?Attributes
    {
        return $frame->attrs?->finishTyped();
    }

    private function position(Frame $frame): ?Position
    {
        return $this->positions === null || $this->positions->scope?->depth === 0
            ? null : $this->positions->typedPosition($frame->start, $frame->end);
    }
}
