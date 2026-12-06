<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Generated\Tables;

/**
 * Holds block findings against open frames and resolves their paths after readonly closure.
 *
 * @internal
 */
final class TypedFindings
{
    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\TypedFindingNote>
     */
    private array $notes = [];

    public function __construct(private string $source)
    {
    }

    public function note(Frame $frame, DiagnosticCode $code, int $from = -1): void
    {
        $this->notes[] = new TypedFindingNote($frame, $code, $from);
    }

    public function noteFrame(Frame $frame): void
    {
        foreach ($frame->findings as [$code, $from]) {
            $this->note($frame, DiagnosticCode::from($code), $from);
        }
    }

    /**
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedDiagnostic>
     */
    public function finish(Document $root): array
    {
        if ($this->notes === []) {
            return [];
        }
        $paths = (new TypedNodePaths())->collect($root);
        $out = [];
        foreach ($this->notes as $note) {
            $node = $note->frame->handle;
            if (!$node instanceof Node || !isset($paths[$node])) {
                throw new LogicException('Typed finding target is absent from the closed tree');
            }
            $catalog = Tables::DIAGNOSTICS[$note->code->value] ?? null;
            if ($catalog === null) {
                throw new LogicException('Typed finding code is absent from the diagnostic catalog');
            }
            [$severity, $channel] = $catalog;
            $out[] = new TypedDiagnostic(
                $note->code,
                Severity::from($severity),
                Channel::from($channel),
                ParseMessages::ofFrame($note->code->value, $this->source, $note->frame, $node->type(), $note->from),
                $paths[$node],
                $this->range($note),
            );
        }

        return $out;
    }

    private function range(TypedFindingNote $note): ?ByteRange
    {
        $from = $note->from;
        if ($from < 0) {
            $node = $note->frame->handle;
            $pos = $node instanceof Node ? (get_object_vars($node)['pos'] ?? null) : null;

            if ($pos instanceof Position) {
                return new ByteRange($pos->startOffset, $pos->endOffset);
            }
            $frame = $note->frame;

            return $frame->start >= 0 && $frame->end >= $frame->start
                ? new ByteRange($frame->start, $frame->end) : null;
        }
        $end = $from + 1;
        if ($note->code === DiagnosticCode::FenceTitleSyntax) {
            $end = strpos($this->source, "\n", $from);
            $end = $end === false ? strlen($this->source) : $end;
            if ($end > $from && $this->source[$end - 1] === "\r") {
                $end--;
            }
            if (
                !($note->frame->handle instanceof Node && $note->frame->handle->type() === NodeType::CodeBlock)
                || $this->source[$from] !== "\t"
                || ($this->source[$from - 1] ?? '') !== '`'
            ) {
                $from += strspn($this->source, " \t", $from, $end - $from);
            }
        }
        if ($note->code === DiagnosticCode::FenceOpenerFallback && $this->source[$from] === '{') {
            $close = strpos($this->source, '}', $from);
            if ($close !== false) {
                $end = $close + 1;
            }
        }

        return new ByteRange($from, $end);
    }
}
