<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\Finisher;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Utf8;

/**
 * Finalizes inline frame content into generated readonly nodes.
 *
 * @internal
 */
final class TypedInlineFactory
{
    /**
     * @var string
     */
    private const PLAIN_SPECIALS = "\\`\$<{}%:@#[]^*/\n";

    public function __construct(private string $source, private ?TreeEncoder $positions)
    {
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
                role: $frame->role,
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
        $content = new Frame(Frame::PARAGRAPH, $start);
        $content->spans = $caption->spans;
        $paragraph = new Paragraph(
            children: $this->plainInline($content, $hardBreaks),
            pos: $this->positions?->typedPosition($start, $caption->end),
        );
        $closed = new Caption(
            children: [$paragraph],
            pos: $this->position($caption),
        );
        $position = $this->positions?->typedPosition($frame->start, $caption->end);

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
     * The no-token inline case closes directly to a readonly text node.
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function plainInline(Frame $frame, bool $hardBreaks = false): array
    {
        if (count($frame->spans) !== 2) {
            return $this->plainMultiline($frame, $hardBreaks);
        }
        [$start, $end] = $frame->spans;
        $raw = substr($this->source, $start, max(0, $end - $start));
        $value = Content::trimEnd($raw);
        if ($value === '') {
            return [];
        }
        $atom = $this->inlineAtom($value, $start);
        if ($atom !== null) {
            return [$atom];
        }
        $runs = $this->simpleRuns($value, $start);
        if ($runs !== null) {
            return $runs;
        }
        $escaped = $this->escapedRuns($value, $start);
        if ($escaped !== null) {
            return $escaped;
        }
        if (!$this->plainSegment($value)) {
            throw new LogicException('Tokenized inline closure is not implemented');
        }

        return [
            new Text(
                Utf8::repairIfNeeded($value),
                pos: $this->positions?->typedPosition($start, $start + strlen($value)),
            ),
        ];
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function simpleRuns(string $value, int $start): ?array
    {
        $children = [];
        $literal = 0;
        $length = strlen($value);
        for ($at = 0; $at < $length; $at++) {
            $mark = $value[$at];
            if (!str_contains('*/`', $mark) || ($at > 0 && !str_contains(" \t", $value[$at - 1]))) {
                continue;
            }
            $close = strpos($value, $mark, $at + 1);
            if ($close === false || ($close + 1 < $length && !str_contains(" \t.,!?;:)", $value[$close + 1]))) {
                continue;
            }
            $atom = $this->inlineAtom(substr($value, $at, $close - $at + 1), $start + $at);
            if ($atom === null) {
                continue;
            }
            $prefix = substr($value, $literal, $at - $literal);
            if (!$this->plainSegment($prefix)) {
                return null;
            }
            if ($prefix !== '') {
                $children[] = $this->text($prefix, $start + $literal);
            }
            $children[] = $atom;
            $at = $close;
            $literal = $close + 1;
        }
        if ($children === []) {
            return null;
        }
        $tail = substr($value, $literal);
        if (!$this->plainSegment($tail)) {
            return null;
        }
        if ($tail !== '') {
            $children[] = $this->text($tail, $start + $literal);
        }

        return $children;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function escapedRuns(string $value, int $start): ?array
    {
        if (!str_contains($value, '\\') || Finisher::replaces($value)) {
            return null;
        }
        $children = [];
        $text = '';
        $textStart = 0;
        $length = strlen($value);
        for ($at = 0; $at < $length;) {
            $char = $value[$at];
            if ($char !== '\\') {
                if (!$this->plainSegment($char)) {
                    return null;
                }
                $text .= $char;
                $at++;

                continue;
            }
            $next = $value[$at + 1] ?? '';
            if ($next !== '' && ctype_punct($next)) {
                $text .= $next;
                $at += 2;

                continue;
            }
            if ($next !== ' ' && $next !== '') {
                return null;
            }
            if ($text !== '') {
                $children[] = new Text(
                    Utf8::repairIfNeeded($text),
                    pos: $this->positions?->typedPosition($start + $textStart, $start + $at),
                );
                $text = '';
            }
            $end = $at + ($next === '' ? 1 : 2);
            $position = $this->positions?->typedPosition($start + $at, $start + $end);
            $children[] = $end === $length ? new HardBreak(pos: $position) : new NonBreakingSpace(pos: $position);
            $at = $end;
            $textStart = $at;
        }
        if ($text !== '') {
            $children[] = new Text(
                Utf8::repairIfNeeded($text),
                pos: $this->positions?->typedPosition($start + $textStart, $start + $length),
            );
        }

        return $children;
    }

    private function plainSegment(string $value): bool
    {
        return strcspn($value, self::PLAIN_SPECIALS) === strlen($value) && !Finisher::replaces($value);
    }

    private function text(string $value, int $start): Text
    {
        return new Text(
            Utf8::repairIfNeeded($value),
            pos: $this->positions?->typedPosition($start, $start + strlen($value)),
        );
    }

    /**
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function plainMultiline(Frame $frame, bool $hardBreaks): array
    {
        $spans = $frame->spans;
        $count = count($spans);
        if ($count < 4 || $count % 2 !== 0) {
            throw new LogicException('Inline spans are invalid');
        }
        $children = [];
        $previousEnd = null;
        $pendingBreakStart = null;
        for ($at = 0; $at < $count; $at += 2) {
            $start = $spans[$at];
            $end = $spans[$at + 1];
            $raw = substr($this->source, $start, max(0, $end - $start));
            $trimmed = Content::trimEnd($raw);
            $lineEnd = $start + strlen($trimmed);
            $line = new Frame(Frame::PARAGRAPH, $start);
            $line->spans = [$start, $lineEnd];
            $inlines = $this->plainInline($line);
            if ($inlines === []) {
                throw new LogicException('Empty multiline inline closure needs pairing');
            }
            if ($previousEnd !== null) {
                $position = $this->positions?->typedPosition($pendingBreakStart ?? $previousEnd, $start);
                $children[] = $pendingBreakStart !== null || $hardBreaks
                    ? new HardBreak(pos: $position) : new SoftBreak(pos: $position);
            }
            $pendingBreakStart = null;
            $last = $inlines[count($inlines) - 1];
            if ($at + 2 < $count && $last instanceof HardBreak) {
                array_pop($inlines);
                $pendingBreakStart = str_ends_with($trimmed, '\\ ') ? $lineEnd - 2 : $lineEnd - 1;
            }
            array_push($children, ...$inlines);
            $previousEnd = $lineEnd;
        }

        return $children;
    }

    private function inlineAtom(string $value, int $start): ?InlineContent
    {
        $length = strlen($value);
        if ($length < 3 || $value[0] !== $value[-1]) {
            return null;
        }
        $mark = $value[0];
        $inner = substr($value, 1, -1);
        $end = $start + $length;
        if ($mark === '`' && strcspn($inner, "`\r\n") === strlen($inner)) {
            return new Code(Utf8::repairIfNeeded($inner), pos: $this->positions?->typedPosition($start, $end));
        }
        if (
            ($mark !== '*' && $mark !== '/') || !ctype_alnum($inner[0]) || !ctype_alnum($inner[-1])
            || strcspn($inner, Scanner::SPECIALS . Tables::SMART_TRIGGERS) !== strlen($inner)
        ) {
            return null;
        }
        $child = new Text(Utf8::repairIfNeeded($inner), pos: $this->positions?->typedPosition($start + 1, $end - 1));

        return $mark === '*'
            ? new Strong([$child], pos: $this->positions?->typedPosition($start, $end))
            : new Emphasis([$child], pos: $this->positions?->typedPosition($start, $end));
    }

    private function attributes(Frame $frame): ?Attributes
    {
        return $frame->attrs?->finishTyped();
    }

    private function position(Frame $frame): ?Position
    {
        return $this->positions?->typedPosition($frame->start, $frame->end);
    }
}
