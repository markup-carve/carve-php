<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Utf8;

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

    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\TypedFindingNote>
     */
    private array $deferredDefinitions = [];

    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\TypedFindingNote>
     */
    private array $deferredSnippets = [];

    /**
     * @var array<int, array<string, true>>
     */
    private array $definitions = [];

    /**
     * @var list<\MarkupCarve\Carve\Block\Frame>
     */
    private array $authored = [];

    /**
     * @var array<string, true>
     */
    private array $snippetDefinitions = [];

    public function __construct(private string $source)
    {
    }

    public function note(
        Frame $frame,
        DiagnosticCode $code,
        int $from = -1,
        ?string $message = null,
        ?ByteRange $range = null,
    ): void {
        $this->notes[] = new TypedFindingNote($frame, $code, $from, $message, $range);
    }

    public function noteFrame(Frame $frame): void
    {
        foreach ($frame->findings as [$code, $from]) {
            $this->note($frame, DiagnosticCode::from($code), $from);
        }
    }

    public function includeWithoutResolver(Frame $frame, IncludeNode $node): void
    {
        $path = $node->path;
        if (str_starts_with($path, '/')) {
            $path = '[absolute path]';
        } elseif (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $path) === 1) {
            $path = '[URI]';
        }
        $code = DiagnosticCode::IncludeNoResolver;
        $this->note($frame, $code, message: Message::fill($code->value, ['path' => $path]));
    }

    public function authored(Frame $frame): void
    {
        if ($frame->attrs?->id !== null) {
            $this->authored[] = $frame;
        }
    }

    public function authoredNode(Node $node, ?Attrs $attrs, int $start, int $end): void
    {
        if ($attrs?->id === null) {
            return;
        }
        $frame = new Frame(Frame::TABLE, $start);
        $frame->end = $end;
        $frame->attrs = $attrs;
        $frame->handle = $node;
        $this->authored[] = $frame;
    }

    /**
     * A node registered with an authored id was copied into the closed tree (a promoted body header row or cell).
     */
    public function replaced(Node $old, Node $new): void
    {
        foreach ($this->authored as $frame) {
            if ($frame->handle === $old) {
                $frame->handle = $new;
            }
        }
    }

    public function duplicateAuthoredIds(Document $root): void
    {
        $ids = [];
        foreach ($this->authored as $frame) {
            $attrs = $frame->attrs;
            if ($frame->kind === Frame::INCLUDE || $attrs?->id === null) {
                continue;
            }
            $range = $attrs->idRange;
            if ($frame->kind === Frame::FRONTMATTER && $range !== null) {
                $range[0] = $frame->start;
            }
            $ids[] = new TypedAuthoredId(
                $frame,
                Utf8::repairIfNeeded($attrs->id),
                $range === null ? null : new ByteRange($range[0], $range[1]),
            );
        }
        if (!$this->repeatsAnId($ids)) {
            return;
        }
        $targets = [];
        foreach ($this->notes as $note) {
            if ($note->frame->handle instanceof Node) {
                $targets[] = $note->frame->handle;
            }
        }
        $paths = (new TypedNodePaths())->collect($root, $targets);
        usort($ids, function (TypedAuthoredId $left, TypedAuthoredId $right) use ($paths): int {
            $leftNode = $left->frame->handle;
            $rightNode = $right->frame->handle;
            if ($leftNode instanceof Node && $rightNode instanceof Node && isset($paths[$leftNode], $paths[$rightNode])) {
                $leftPath = $paths[$leftNode];
                $rightPath = $paths[$rightNode];
                if (str_starts_with($rightPath, $leftPath . '/')) {
                    return -1;
                }
                if (str_starts_with($leftPath, $rightPath . '/')) {
                    return 1;
                }
            }

            return $left->order() <=> $right->order();
        });
        $seen = [];
        foreach ($ids as $entry) {
            if (isset($seen[$entry->id])) {
                $code = DiagnosticCode::DuplicateId;
                $this->note(
                    $entry->frame,
                    $code,
                    message: Message::fill($code->value, ['explicit' => $entry->id]),
                    range: $entry->range,
                );
            }
            $seen[$entry->id] = true;
        }
    }

    /**
     * Document-order paths are only needed to decide which of two equal ids comes first.
     *
     * @param list<\MarkupCarve\Carve\Diagnostics\TypedAuthoredId> $ids
     */
    private function repeatsAnId(array $ids): bool
    {
        $seen = [];
        foreach ($ids as $entry) {
            if (isset($seen[$entry->id])) {
                return true;
            }
            $seen[$entry->id] = true;
        }

        return false;
    }

    public function snippetDefinition(Frame $frame): void
    {
        $name = Utf8::repairIfNeeded($frame->value);
        if (isset($this->snippetDefinitions[$name])) {
            $code = DiagnosticCode::DuplicateSnippet;
            $this->deferredSnippets[] = new TypedFindingNote(
                $frame,
                $code,
                message: Message::fill($code->value, ['name' => $name]),
                range: $frame->start < 0 ? null : new ByteRange($frame->start + 1, $frame->start + 2 + strlen($name)),
            );
        }
        $this->snippetDefinitions[$name] = true;
    }

    public function definition(Frame $frame, bool $topLevel): void
    {
        if (!$topLevel) {
            return;
        }
        $code = match ($frame->kind) {
            Frame::LINK_DEF => DiagnosticCode::DuplicateLinkReferenceDefinition,
            Frame::FOOTNOTE => DiagnosticCode::DuplicateFootnoteDefinition,
            Frame::ABBR_DEF => DiagnosticCode::DuplicateAbbreviationDefinition,
            default => null,
        };
        if ($code === null) {
            return;
        }
        $key = Utf8::repairIfNeeded($frame->value);
        if (isset($this->definitions[$frame->kind][$key])) {
            $this->deferredDefinitions[] = new TypedFindingNote(
                $frame,
                $code,
                message: Message::fill($code->value, ['label' => $key]),
                range: $frame->kind === Frame::FOOTNOTE ? $this->footnoteMarker($frame) : null,
            );

            return;
        }
        $this->definitions[$frame->kind][$key] = true;
    }

    public function finishDefinitions(): void
    {
        array_push($this->notes, ...$this->deferredDefinitions, ...$this->deferredSnippets);
        $this->deferredDefinitions = [];
        $this->deferredSnippets = [];
    }

    private function footnoteMarker(Frame $frame): ?ByteRange
    {
        $start = $frame->start;
        if ($start < 0) {
            return null;
        }
        $lineEnd = strpos($this->source, "\n", $start);
        $limit = $lineEnd === false ? strlen($this->source) : $lineEnd;
        for ($at = $start + 2; $at + 1 < $limit; $at++) {
            if ($this->source[$at] === '\\') {
                $at++;

                continue;
            }
            if ($this->source[$at] === ']' && $this->source[$at + 1] === ':') {
                return new ByteRange($start, $at + 2);
            }
        }

        return null;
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
        $targets = [];
        foreach ($this->notes as $note) {
            if ($note->frame->handle instanceof Node) {
                $targets[] = $note->frame->handle;
            }
        }
        $paths = (new TypedNodePaths())->collect($root, $targets);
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
                $note->message ?? ParseMessages::ofFrame($note->code->value, $this->source, $note->frame, $node->type(), $note->from),
                $paths[$node],
                $note->range ?? $this->range($note),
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
