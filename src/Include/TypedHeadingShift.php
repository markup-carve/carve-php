<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Inline\InlineSyntax;
use MarkupCarve\Carve\Resolve\PlainText;
use function is_int;
use function is_string;

/**
 * C2-N-030 to C2-N-033: `shift` moves the heading levels of an expanded include, clamped to 1 to 6, before the
 * headings close.
 *
 * @internal
 */
final readonly class TypedHeadingShift
{
    /**
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindings $findings
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    public function __construct(private TypedFindings $findings, private ?array $quotes)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $items
     */
    public function apply(array $items): void
    {
        $this->sequence($items, 0);
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $items
     * @param int $context The level of the heading before, which `shift=auto` continues.
     */
    private function sequence(array $items, int $context): int
    {
        foreach ($items as $item) {
            if (!$item instanceof TypedFrameBuilder) {
                continue;
            }
            if ($item->kind === Frame::HEADING) {
                $context = $item->frame()->level;

                continue;
            }
            $expansion = $item->expansion;
            if ($expansion === null) {
                $this->sequence($item->children, $context);

                continue;
            }
            $amount = $this->amount($item, $expansion, $context);
            if ($amount !== 0) {
                $this->change($expansion, $amount);
            }
            $context = $this->sequence($expansion->children, $context);
        }

        return $context;
    }

    private function amount(TypedFrameBuilder $include, TypedExpansion $expansion, int $context): int
    {
        $node = $include->closed;
        $shift = $node instanceof IncludeNode ? $node->options?->shift : null;
        if (is_int($shift)) {
            return $shift;
        }
        $minimum = is_string($shift) ? $this->minimum($expansion->children) : null;

        return $minimum === null ? 0 : $context + 1 - $minimum;
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $items
     */
    private function minimum(array $items): ?int
    {
        $minimum = null;
        $stack = $items;
        while ($stack !== []) {
            $item = array_pop($stack);
            if (!$item instanceof TypedFrameBuilder) {
                continue;
            }
            if ($item->kind === Frame::HEADING) {
                $minimum = min($minimum ?? 7, $item->frame()->level);
            }
            array_push($stack, ...$item->children, ...$item->expansion->children ?? []);
        }

        return $minimum;
    }

    /**
     * C2-N-087: walks the expansion in document order, so the first reach of a clamped heading comes first.
     */
    private function change(TypedExpansion $expansion, int $amount): void
    {
        $stack = [];
        foreach (array_reverse($expansion->children) as $child) {
            if ($child instanceof TypedFrameBuilder) {
                $stack[] = new TypedShiftEntry($child, $expansion, $child->leaves);
            }
        }
        while ($stack !== []) {
            $entry = array_pop($stack);
            $item = $entry->builder;
            if ($item->kind === Frame::HEADING) {
                $this->level($entry, $amount);
            }
            $leaves = $item->leaves ?? $entry->leaves;
            foreach (array_reverse($item->children) as $child) {
                if ($child instanceof TypedFrameBuilder) {
                    $stack[] = new TypedShiftEntry($child, $entry->expansion, $leaves);
                }
            }
            foreach (array_reverse($item->expansion->children ?? []) as $child) {
                if ($child instanceof TypedFrameBuilder && $item->expansion !== null) {
                    $stack[] = new TypedShiftEntry($child, $item->expansion, $child->leaves);
                }
            }
        }
    }

    private function level(TypedShiftEntry $entry, int $amount): void
    {
        $frame = $entry->builder->frame();
        $value = $frame->level + $amount;
        $frame->level = max(1, min(6, $value));
        if ($frame->level === $value || $entry->leaves === null) {
            return;
        }
        $mode = $entry->builder->hardBreaks ? InlineSyntax::HARD_BREAKS : 0;
        $text = PlainText::of($entry->leaves->parseInline($frame->spans, $mode), quotes: $this->quotes);
        $code = DiagnosticCode::IncludeHeadingClamp;
        $message = Message::fill($code->value, ['text' => $text, 'level' => $frame->level]);
        $this->findings->includeNote($frame, $code, $message, $entry->expansion->origin);
    }
}
