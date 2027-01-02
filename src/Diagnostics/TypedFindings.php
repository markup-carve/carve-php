<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Extension\ClaimMoves;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Layout\SourceLines;
use MarkupCarve\Carve\Utf8;
use WeakMap;
use function strlen;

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

    /**
     * Every snippet definition of this parse, for the document-wide check once includes expanded (C2-N-090).
     *
     * @var list<\MarkupCarve\Carve\Block\Frame>
     */
    private array $snippetFrames = [];

    /**
     * Duplicate definitions inside expanded includes, each include a scope of its own (C2-N-053, C2-N-055).
     *
     * @var list<\MarkupCarve\Carve\Diagnostics\TypedFindingNote>
     */
    private array $includeDefinitions = [];

    /**
     * The findings of expanded includes; their inline ids are known only once their content closes.
     *
     * @var list<self>
     */
    private array $adopted = [];

    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\TypedIdSpan>
     */
    private array $idSpans = [];

    public readonly TypedFindingOrigin $origin;

    private ?TypedNodePaths $paths = null;

    public function __construct(private string $source, ?TypedFindingOrigin $origin = null)
    {
        $this->origin = $origin ?? new TypedFindingOrigin($source);
    }

    private function nodePaths(): TypedNodePaths
    {
        return $this->paths ??= new TypedNodePaths();
    }

    /**
     * Takes over the findings of an expanded include, after those recorded so far (C2-T-020).
     */
    public function adopt(self $inner): void
    {
        array_push($this->notes, ...$inner->notes);
        array_push($this->includeDefinitions, ...$inner->deferredDefinitions, ...$inner->includeDefinitions);
        $this->adopted[] = $inner;
    }

    /**
     * Takes over the findings of a section include's file (C2-N-025): a finding on a block the section leaves out keeps
     * no path. `$whole` is the closed parse of the same file, which holds those blocks.
     *
     * @param self $inner
     * @param self $whole
     * @param \Closure(\MarkupCarve\Carve\Block\Frame): bool $selected
     */
    public function adoptSection(self $inner, self $whole, Closure $selected): void
    {
        $twins = $whole->notes;
        foreach ($inner->notes as $note) {
            if ($selected($note->frame)) {
                $this->notes[] = $note;

                continue;
            }
            $this->notes[] = $this->detached($note, $twins);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindingNote $note
     * @param array<int, \MarkupCarve\Carve\Diagnostics\TypedFindingNote> $twins
     *
     * @throws \LogicException
     */
    private function detached(TypedFindingNote $note, array &$twins): TypedFindingNote
    {
        foreach ($twins as $at => $twin) {
            if ($twin->code === $note->code && $twin->frame->start === $note->frame->start && $twin->from === $note->from) {
                unset($twins[$at]);

                return new TypedFindingNote(
                    $twin->frame,
                    $twin->code,
                    $twin->from,
                    $twin->message,
                    $twin->range,
                    $twin->origin ?? $note->origin,
                    true,
                );
            }
        }

        throw new LogicException('A section file finding is absent from the closed parse of the file');
    }

    /**
     * C2-N-053: a definition whose key the include scope already holds, in tree order.
     */
    public function repeatedDefinition(self $inner, Frame $frame): void
    {
        $note = $inner->duplicate($frame);
        if ($note !== null) {
            $this->includeDefinitions[] = $note;
        }
    }

    /**
     * Counts the authored ids another parse holds in a source range with this document's.
     */
    public function adoptIds(TypedIdSpan $span): void
    {
        $this->idSpans[] = $span;
    }

    /**
     * A finding on an include directive, counted in the file that holds the directive.
     */
    public function includeNote(
        Frame $frame,
        DiagnosticCode $code,
        string $message,
        TypedFindingOrigin $origin,
        ?ByteRange $range = null,
    ): void {
        $this->notes[] = new TypedFindingNote($frame, $code, message: $message, range: $range, origin: $origin);
    }

    public function note(
        Frame $frame,
        DiagnosticCode $code,
        int $from = -1,
        ?string $message = null,
        ?ByteRange $range = null,
    ): void {
        $this->notes[] = new TypedFindingNote($frame, $code, $from, $message, $range, $this->origin);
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

    /**
     * C2-A-039: the first node in document order holds an id; each later one is reported.
     */
    public function duplicateAuthoredIds(Document $root): void
    {
        $seen = [];
        foreach ($this->orderedIds($root) as $entry) {
            if (isset($seen[$entry->id])) {
                $code = DiagnosticCode::DuplicateId;
                $this->notes[] = new TypedFindingNote(
                    $entry->frame,
                    $code,
                    message: Message::fill($code->value, ['explicit' => $entry->id]),
                    range: $entry->range,
                    origin: $entry->origin,
                );
            }
            $seen[$entry->id] = true;
        }
    }

    /**
     * The authored ids of the tree in document order, or none when no id repeats.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedAuthoredId>
     */
    private function orderedIds(Document $root): array
    {
        $ids = $this->inTree($this->authoredIds(), $root);
        if (!$this->repeatsAnId($ids)) {
            return [];
        }
        $targets = [];
        foreach ($ids as $entry) {
            if ($entry->frame->handle instanceof Node) {
                $targets[] = $entry->frame->handle;
            }
        }
        $paths = $this->nodePaths()->resolve($root, $targets);
        usort($ids, $this->adopted === [] && $this->idSpans === [] ? $this->bySource($paths) : $this->byTree($paths));

        return $ids;
    }

    /**
     * The authored ids of this parse and of the includes it took over.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedAuthoredId>
     */
    private function authoredIds(): array
    {
        $ids = [];
        foreach ($this->sources() as $span) {
            $findings = $span->findings;
            foreach ($findings->authored as $frame) {
                $attrs = $frame->attrs;
                if ($frame->kind === Frame::INCLUDE || $attrs?->id === null || !$span->holds($frame->start)) {
                    continue;
                }
                if ($findings->inSnippetValue($frame->start)) {
                    continue;
                }
                $range = $attrs->idRange;
                if ($frame->kind === Frame::FRONTMATTER && $range !== null) {
                    // CC-1603: a metadata key is reported from the start of its block.
                    $range[0] = $frame->start;
                }
                // C2-N-069: in an included file the range counts from the file's start.
                $delta = $findings->origin->delta;
                $ids[] = new TypedAuthoredId(
                    $frame,
                    Utf8::repairIfNeeded($attrs->id),
                    $range === null ? null : new ByteRange($range[0] + $delta, $range[1] + $delta),
                    $findings->origin,
                    $span->inTreeOnly,
                );
            }
        }

        return $ids;
    }

    /**
     * A node before the nodes inside it, then source order.
     *
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $paths
     *
     * @return \Closure(\MarkupCarve\Carve\Diagnostics\TypedAuthoredId, \MarkupCarve\Carve\Diagnostics\TypedAuthoredId): int
     */
    private function bySource(WeakMap $paths): Closure
    {
        return static function (TypedAuthoredId $left, TypedAuthoredId $right) use ($paths): int {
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
        };
    }

    /**
     * Offsets of different files do not compare: with expanded includes, ids order by their place in the tree.
     *
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $paths
     *
     * @return \Closure(\MarkupCarve\Carve\Diagnostics\TypedAuthoredId, \MarkupCarve\Carve\Diagnostics\TypedAuthoredId): int
     */
    private function byTree(WeakMap $paths): Closure
    {
        $order = new TypedNodePaths();

        return static fn (TypedAuthoredId $left, TypedAuthoredId $right): int => $order->compare(
            $left->frame->handle instanceof Node ? $paths[$left->frame->handle] ?? '' : '',
            $right->frame->handle instanceof Node ? $paths[$right->frame->handle] ?? '' : '',
        );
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

    /**
     * C2-A-039: an id in the value of a snippet definition is no anchor. The definitions stand in source order.
     */
    private function inSnippetValue(int $offset): bool
    {
        [$low, $high] = [0, count($this->snippetFrames)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->snippetFrames[$middle]->end <= $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $offset >= 0 && isset($this->snippetFrames[$low]) && $this->snippetFrames[$low]->start <= $offset;
    }

    public function snippetDefinition(Frame $frame): void
    {
        $this->snippetFrames[] = $frame;
        $name = Utf8::repairIfNeeded($frame->value);
        if (isset($this->snippetDefinitions[$name])) {
            $this->deferredSnippets[] = $this->duplicateSnippet($frame, $this->origin);
        }
        $this->snippetDefinitions[$name] = true;
    }

    private function duplicateSnippet(Frame $frame, TypedFindingOrigin $origin): TypedFindingNote
    {
        $name = Utf8::repairIfNeeded($frame->value);
        $code = DiagnosticCode::DuplicateSnippet;
        $start = $frame->start + $origin->delta;

        return new TypedFindingNote(
            $frame,
            $code,
            message: Message::fill($code->value, ['name' => $name]),
            range: $frame->start < 0 ? null : new ByteRange($start + 1, $start + 2 + strlen($name)),
            origin: $origin,
        );
    }

    /**
     * C2-N-090 across expanded includes: the first definition of a name in document order counts.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedFindingNote>
     */
    private function documentSnippets(Document $root): array
    {
        $entries = [];
        $targets = [];
        foreach ($this->sources() as $span) {
            foreach ($span->findings->snippetFrames as $frame) {
                if ($span->holds($frame->start) && $frame->handle instanceof Node) {
                    $entries[] = new TypedAuthoredId(
                        $frame,
                        Utf8::repairIfNeeded($frame->value),
                        null,
                        $span->findings->origin,
                        $span->inTreeOnly,
                    );
                    $targets[] = $frame->handle;
                }
            }
        }
        $entries = $this->inTree($entries, $root);
        usort($entries, $this->byTree($this->nodePaths()->resolve($root, $targets)));
        $seen = [];
        $notes = [];
        foreach ($entries as $entry) {
            if (isset($seen[$entry->id])) {
                $notes[] = $this->duplicateSnippet($entry->frame, $entry->origin ?? $this->origin);
            }
            $seen[$entry->id] = true;
        }

        return $notes;
    }

    /**
     * Drops the entries of a parse a section include took only some blocks from, for nodes outside the tree.
     *
     * @param list<\MarkupCarve\Carve\Diagnostics\TypedAuthoredId> $entries
     * @param \MarkupCarve\Carve\Ast\Node\Document $root
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedAuthoredId>
     */
    private function inTree(array $entries, Document $root): array
    {
        $partial = [];
        $any = false;
        foreach ($entries as $entry) {
            $any = $any || $entry->inTreeOnly;
            if ($entry->inTreeOnly && $entry->frame->handle instanceof Node) {
                $partial[] = $entry->frame->handle;
            }
        }
        if (!$any) {
            return $entries;
        }
        $paths = $this->nodePaths()->resolve($root, $partial);
        $out = [];
        foreach ($entries as $entry) {
            $handle = $entry->frame->handle;
            if (!$entry->inTreeOnly || ($handle instanceof Node && isset($paths[$handle]))) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * This parse, the includes it took over, and the outside definitions an include selection took from another parse.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedIdSpan>
     */
    private function sources(): array
    {
        $out = [];
        foreach ([$this, ...$this->adopted] as $findings) {
            $out[] = new TypedIdSpan($findings, PHP_INT_MIN, PHP_INT_MAX);
        }

        return [...$out, ...$this->idSpans];
    }

    public function definition(Frame $frame, bool $topLevel): void
    {
        if (!$topLevel) {
            return;
        }
        $key = Utf8::repairIfNeeded($frame->value);
        if (isset($this->definitions[$frame->kind][$key])) {
            $note = $this->duplicate($frame);
            if ($note !== null) {
                $this->deferredDefinitions[] = $note;
            }

            return;
        }
        $this->definitions[$frame->kind][$key] = true;
    }

    private function duplicate(Frame $frame): ?TypedFindingNote
    {
        $code = match ($frame->kind) {
            Frame::LINK_DEF => DiagnosticCode::DuplicateLinkReferenceDefinition,
            Frame::FOOTNOTE => DiagnosticCode::DuplicateFootnoteDefinition,
            Frame::ABBR_DEF => DiagnosticCode::DuplicateAbbreviationDefinition,
            default => null,
        };

        return $code === null ? null : $this->duplicateNote($frame, $code, Utf8::repairIfNeeded($frame->value));
    }

    private function duplicateNote(Frame $frame, DiagnosticCode $code, string $key): TypedFindingNote
    {
        return new TypedFindingNote(
            $frame,
            $code,
            message: Message::fill($code->value, ['label' => $key]),
            range: $frame->kind === Frame::FOOTNOTE ? $this->footnoteMarker($frame) : null,
            origin: $this->origin,
        );
    }

    public function finishDefinitions(Document $root): void
    {
        $snippets = $this->adopted === [] && $this->idSpans === [] ? $this->deferredSnippets : $this->documentSnippets($root);
        array_push($this->notes, ...$this->deferredDefinitions, ...$this->includeDefinitions, ...$snippets);
        $this->deferredDefinitions = [];
        $this->includeDefinitions = [];
        $this->deferredSnippets = [];
    }

    private function footnoteMarker(Frame $frame): ?ByteRange
    {
        // C2-B-085: the marker stands behind the attribute lines of the definition.
        $start = max($frame->start, $frame->own);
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
                // The duplicate range of an included file counts from the file's start, not the selection's.
                return new ByteRange($start + $this->origin->delta, $at + 2 + $this->origin->delta);
            }
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $root
     * @param \MarkupCarve\Carve\Extension\ClaimMoves|null $moves Where the claim pass put the nodes, once it changed
     *   the tree.
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered The extensions with a renderer
     *   (`Options::$rendered`).
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedDiagnostic>
     */
    public function finish(Document $root, ?ClaimMoves $moves = null, array $rendered = []): array
    {
        if ($this->notes === [] && $moves === null) {
            return [];
        }
        $targets = [];
        foreach ($this->notes as $note) {
            if (!$note->detached && $note->frame->handle instanceof Node) {
                $targets[] = $note->frame->handle;
            }
        }
        $paths = $this->nodePaths()->resolve($root, $targets);
        $moved = $moves === null ? null : new ClaimedPaths($root, $moves, $paths, $rendered);
        $out = [];
        foreach ($this->notes as $note) {
            $node = $note->frame->handle;
            if ($note->detached && $node instanceof Node) {
                $out[] = $this->diagnostic($note, $node, null);

                continue;
            }
            if (!$node instanceof Node || !isset($paths[$node])) {
                throw new LogicException('Typed finding target is absent from the closed tree');
            }
            if ($moved === null) {
                $out[] = $this->diagnostic($note, $node, $paths[$node]);
            } elseif ($note->code !== DiagnosticCode::DuplicateId) {
                $out[] = $this->diagnostic($note, $node, $moved->of($node));
            }
        }
        if ($moved !== null) {
            array_push($out, ...$this->claimedDuplicates($root, $moved));
        }

        return $out;
    }

    /**
     * The duplicate ids once a claim pass changed the tree, which the engine finds after the claims.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\TypedDiagnostic>
     */
    private function claimedDuplicates(Document $root, ClaimedPaths $moved): array
    {
        $code = DiagnosticCode::DuplicateId;
        $out = [];
        foreach ($moved->duplicates($this->inTree($this->authoredIds(), $root)) as [$entry, $path]) {
            $node = $entry->frame->handle;
            if (!$node instanceof Node) {
                continue;
            }
            $note = new TypedFindingNote(
                $entry->frame,
                $code,
                message: Message::fill($code->value, ['explicit' => $entry->id]),
                range: $entry->range,
                origin: $entry->origin,
            );
            $out[] = $this->diagnostic($note, $node, $path);
        }

        return $out;
    }

    /**
     * @throws \LogicException
     */
    private function diagnostic(TypedFindingNote $note, Node $node, ?string $path): TypedDiagnostic
    {
        $catalog = Tables::DIAGNOSTICS[$note->code->value] ?? null;
        if ($catalog === null) {
            throw new LogicException('Typed finding code is absent from the diagnostic catalog');
        }
        [$severity, $channel] = $catalog;
        $origin = $note->origin ?? $this->origin;

        return new TypedDiagnostic(
            $note->code,
            Severity::from($severity),
            Channel::from($channel),
            $note->message ?? ParseMessages::ofFrame(
                $note->code->value,
                $origin->source,
                $note->frame,
                $node->type(),
                $note->from,
                $origin->lines,
            ),
            $path,
            $note->range ?? $this->range($note, $origin),
            $origin->file,
            includedBy: $origin->file === null ? null : $origin->includedBy,
        );
    }

    private function range(TypedFindingNote $note, TypedFindingOrigin $origin): ?ByteRange
    {
        $source = $origin->source;
        $from = $note->from;
        if ($from < 0) {
            $node = $note->frame->handle;
            $pos = $node instanceof Node && property_exists($node, 'pos') ? $node->pos : null;

            if ($pos instanceof Position) {
                return new ByteRange($pos->startOffset, $pos->endOffset);
            }
            $frame = $note->frame;

            return $frame->start >= 0 && $frame->end >= $frame->start
                ? new ByteRange($frame->start + $origin->delta, $frame->end + $origin->delta) : null;
        }
        $end = $from + 1;
        if ($note->code === DiagnosticCode::FenceTitleSyntax) {
            $end = (new SourceLines($source))->lineEnd($from);
            if (
                !($note->frame->handle instanceof Node && $note->frame->handle->type() === NodeType::CodeBlock)
                || $source[$from] !== "\t"
                || ($source[$from - 1] ?? '') !== '`'
            ) {
                $from += strspn($source, " \t", $from, $end - $from);
            }
        }
        if ($note->code === DiagnosticCode::FenceOpenerFallback && $source[$from] === '{') {
            $close = strpos($source, '}', $from);
            if ($close !== false) {
                $end = $close + 1;
            }
        }

        return new ByteRange($from + $origin->delta, $end + $origin->delta);
    }
}
