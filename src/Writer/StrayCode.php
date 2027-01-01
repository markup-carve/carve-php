<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-088: a loss ends the escape rounds of a block, and the backticks of its texts keep the escapes of the last round.
 * Two of them can form a span. Such a block is written again with a backslash at every backtick of its texts.
 *
 * @phpstan-import-type TreeWrite from \MarkupCarve\Carve\Writer\MovedLayout
 *
 * @internal
 */
final readonly class StrayCode
{
    /**
     * @var int
     */
    private const FIRST_PRIVATE = 0xE100;

    private WrittenLeaves $leaves;

    private NodeRead $read;

    public function __construct()
    {
        $this->leaves = new WrittenLeaves();
        $this->read = new NodeRead();
    }

    /**
     * The write of `$tree` without stray spans, with the nodes kept that a loss beside them takes along (`KeptNodes`).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param TreeWrite $write
     * @param (\Closure(\MarkupCarve\Carve\Writer\WriteResult): bool)|null $losesOnlyBlocks Whether a write lost only the blocks
     *   of table cells, so that its source holds no live text and no stray span.
     */
    public function without(Document $tree, Closure $write, ?Closure $losesOnlyBlocks = null): WriteResult
    {
        $written = $write($tree, null);
        $limit = $this->holdsColspan($written) ? new SpanLimit($this->read, $tree) : null;
        $limited = $limit?->tree();
        if ($limited !== null) {
            // The passes compare the source with the counts that it was written from (C2-W-145).
            return $limit->reported($this->without($limited, $write));
        }
        $spelled = fn (Document $copy, ?MovedLayout $moved = null): ReadWrite => $this->withoutSpans(
            $copy,
            $write($copy, $moved),
            static fn (Document $changed): WriteResult => $write($changed, $moved),
        );
        $first = $losesOnlyBlocks !== null && $losesOnlyBlocks($written) ? new ReadWrite($written)
            : $this->withoutSpans($tree, $written, static fn (Document $changed): WriteResult => $write($changed, null));

        $last = $first->reporting((new KeptNodes())->in($tree, $first, $spelled));
        $kept = $this->withTakenNodes($tree, $last);

        // A report there would change what the passes above write.
        $named = (new OrphanedFields($this->read, $kept->source !== $first->result->source))->with($tree, $kept);
        $alone = fn (Document $small, ?MovedLayout $path): WriteResult => $this->without(
            $small,
            static fn (Document $changed, ?MovedLayout $moved): WriteResult => $write($changed, $path?->then($moved)),
        );

        $named = $last->reporting($named);
        $settled = $named->reporting((new LostCaptions($this->read, $alone))->with($tree, $named));

        $hosts = $settled->reporting((new StandingHosts($this->read))->settled($tree, $settled));

        $standing = $hosts->reporting((new StandingTexts($this->read))->settled($tree, $hosts));

        $standing = $standing->reporting((new StandingBesideComments($this->read))->settled($tree, $standing));

        $moved = (new MovedFields($this->read))->with($tree, $standing);
        $moved = $standing->reporting((new FrontCommentBlanks($this->read))->with($tree, $moved));

        // A report of a column would change which spelling `withoutSpans()` takes, so it comes last.
        $stable = $standing->reporting((new StableEscapes($this->read))->in($tree, $moved));

        return (new LostColumns($this->read))->with($tree, $stable);
    }

    /**
     * `$spelled` with a report for each node that a line comment takes in its source (C2-I-024, C2-W-117), and for each sign
     * that a text takes. The comparison inside a write stops at a text that reads as a construct until `LiveText` escapes
     * it, and it leaves out a block without a report. In the passes above such a report would change what they write.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\ReadWrite $spelled
     */
    private function withTakenNodes(Document $tree, ReadWrite $spelled): WriteResult
    {
        $kept = $spelled->result;
        if ($kept->diagnostics === []) {
            return $kept;
        }
        $read = $spelled->source();
        $found = (new JoinedTextLosses($this->read, $kept, true))->with($tree, $read);
        $found = (new JoinedSignLosses($this->read, $found))->with($tree, $read);

        return $found === $kept ? $kept : new WriteResult($found->source, EntryOrder::sort($tree, $found->diagnostics));
    }

    /**
     * The write of `$tree` with its live text escaped (`LiveText`). Where it reads as a span the tree does not hold, the
     * leaves with one are written with every backtick of their texts escaped, if that gives fewer such spans and loses no
     * more nodes.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written The first write of `$tree`.
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document): \MarkupCarve\Carve\Writer\WriteResult $write
     */
    private function withoutSpans(Document $tree, WriteResult $written, Closure $write): ReadWrite
    {
        $live = new LiveText();
        $spelled = $live->read($tree, $written);
        $first = $spelled->result;
        if (!str_contains($first->source, Atom::TICK)) {
            return $this->withoutStandingSpans($tree, $spelled);
        }
        if ($first->diagnostics === []) {
            return $spelled;
        }
        $leaves = $this->leaves->in($tree);
        $this->addLostTexts($tree, $leaves, $first->diagnostics);
        $before = $this->readingOf($leaves, $spelled);
        $second = $this->escaped($tree, $first, array_intersect_key($leaves, $before->strayed), $write);
        if ($second === null) {
            return $this->withSettledReports($tree, $spelled);
        }
        $after = $this->readingOf($leaves, new ReadWrite($second->result));
        // A leaf that gains nothing keeps its spelling.
        $improved = array_filter(
            $before->strayed,
            static fn (string $path): bool => $after->improves($before, $path),
            ARRAY_FILTER_USE_KEY,
        );
        if (count($improved) < count($before->strayed)) {
            $third = $this->escaped($tree, $first, array_intersect_key($leaves, $improved), $write);
            $last = $third === null ? $before : $this->readingOf($leaves, new ReadWrite($third->result));
            if ($third !== null && $last->isBetterThan($before)) {
                return $this->withSettledReports($tree, new ReadWrite($third->withJoinedCells($tree, $last->source), $last->source));
            }
        }

        return $this->withSettledReports($tree, $after->isBetterThan($before)
            ? new ReadWrite($second->withJoinedCells($tree, $after->source), $after->source) : $spelled);
    }

    /**
     * Whether a report names a column span.
     */
    private function holdsColspan(WriteResult $written): bool
    {
        foreach ($written->diagnostics as $entry) {
            if (str_ends_with((string)$entry->path, '/colspan')) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$written`, which joins no cells, without the reports of column spans that stand in it.
     */
    private function withoutStandingSpans(Document $tree, ReadWrite $written): ReadWrite
    {
        foreach ($written->result->diagnostics as $entry) {
            if (preg_match('~/(?:col)?span$~D', (string)$entry->path) === 1) {
                return $this->withSettledReports($tree, $written);
            }
        }

        return $written;
    }

    /**
     * `$written` with the reports of the column spans that it lost, and without those of cells that stand in it.
     */
    private function withSettledReports(Document $tree, ReadWrite $written): ReadWrite
    {
        if ($written->result->diagnostics === []) {
            return $written;
        }
        $rows = new RowPairs($tree, $written->source());

        return $written->reporting((new StandingCells($rows))->settled((new ColumnSpanReports($rows))->settled($written->result)));
    }

    /**
     * The write of `$tree` with every backtick of the texts in `$chosen` escaped; null where they hold none.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $first
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $chosen
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document): \MarkupCarve\Carve\Writer\WriteResult $write
     */
    private function escaped(Document $tree, WriteResult $first, array $chosen, Closure $write): ?EscapedWrite
    {
        $texts = '';
        foreach ($chosen as $leaf) {
            $texts .= $leaf->text();
        }
        if (!str_contains($texts, Atom::TICK)) {
            return null;
        }
        $marks = $this->unusedCharacters($first->source . $texts);
        $change = fn (string $value, bool $beforeTick): string => $this->marked($value, $marks, $beforeTick);
        $copy = $this->leaves->with($tree, $chosen, $change);
        $written = (new LiveText())->escaped($copy, $write($copy));

        return new EscapedWrite($written->source, $written->diagnostics, $marks);
    }

    /**
     * What `$spelled` reads as beside the tree of `$leaves`.
     *
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     * @param \MarkupCarve\Carve\Writer\ReadWrite $spelled
     */
    private function readingOf(array $leaves, ReadWrite $spelled): StrayReading
    {
        $written = $spelled->result;
        $source = $spelled->source();
        $read = $this->leaves->in($source);
        $losses = new SilentLosses($written);
        $reported = $this->otherLosses($leaves, $written);
        $strayed = [];
        $pairs = new LeafPairs($leaves, $read, $source);
        $silent = [];
        $count = 0;
        foreach ($pairs->all() as $path => [$leaf, $back]) {
            $silent[$path] = count($losses->in($leaf, $back));
            $found = $this->strays($leaf, $back, $written->source);
            $count += $found;
            if ($found > 0 && !$pairs->isJoined()) {
                $strayed[$path] = $found;
            }
        }
        if ($pairs->isJoined()) {
            // The leaves with a loss stand for those with a stray span.
            foreach ($written->diagnostics as $entry) {
                foreach ($this->leafPaths($leaves, (string)$entry->path) as $path) {
                    $strayed[$path] = null;
                }
            }
        }

        return new StrayReading($source, $count, $strayed, $silent, $reported);
    }

    /**
     * How many spans of the leaf `$read` of `$source` neither `$held` nor a report of its texts holds.
     */
    private function strays(WrittenLeaf $held, WrittenLeaf $read, string $source): int
    {
        $left = [];
        foreach ($held->spans as $span) {
            $key = $span->type()->value . ' ' . $this->read->value($span);
            $left[$key] = ($left[$key] ?? 0) + 1;
        }
        $count = 0;
        foreach ($read->spans as $span) {
            $key = $span->type()->value . ' ' . $this->read->value($span);
            $left[$key] = ($left[$key] ?? 0) - 1;
            if ($left[$key] < 0 && !$this->isLost($span, $held, $source)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Whether `$span` stands in a reported text of `$held`, and in no other.
     */
    private function isLost(Node $span, WrittenLeaf $held, string $source): bool
    {
        $pos = $held->lost === [] ? null : $this->read->pos($span);
        if ($pos === null) {
            return false;
        }
        $written = $this->unescaped(substr($source, $pos->startOffset, $pos->endOffset - $pos->startOffset));

        return !str_contains($held->kept, $written)
            && array_filter($held->lost, static fn (string $text): bool => str_contains($text, $written)) !== [];
    }

    /**
     * The path of the leaf that holds the node or field at `$path`, or the paths of the leaves below it.
     *
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     * @param string $path
     *
     * @return array<string>
     */
    private function leafPaths(array $leaves, string $path): array
    {
        $leaf = $this->leafPath($leaves, $path);
        if ($leaf !== null || $path === '') {
            return $leaf === null ? [] : [$leaf];
        }

        return array_filter(array_keys($leaves), static fn (string $below): bool => str_starts_with($below, $path . '/'));
    }

    /**
     * The path of the leaf that holds the node or field at `$path`.
     *
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     * @param string $path
     */
    private function leafPath(array $leaves, string $path): ?string
    {
        $prefix = '';
        foreach (array_slice(explode('/', $path), 1, -1) as $step) {
            $prefix .= '/' . $step;
            if (isset($leaves[$prefix])) {
                return $prefix;
            }
        }

        return null;
    }

    /**
     * Adds each text that `$diagnostics` report to its leaf. A text that lost a line feed keeps its escapes.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private function addLostTexts(Document $tree, array $leaves, array $diagnostics): void
    {
        $reported = [];
        $lossy = [];
        foreach ($diagnostics as $entry) {
            $path = (string)$entry->path;
            $leaf = str_ends_with($path, '/value') ? $this->leafPath($leaves, $path) : null;
            $node = $leaf === null ? null : $this->read->at($tree, substr($path, 0, -strlen('/value')));
            if ($leaf !== null && $node instanceof Text && !str_contains($node->value, "\n")) {
                $leaves[$leaf]->lost[] = $this->unescaped($node->value);
                $reported[spl_object_id($node)] = true;
                $lossy[$leaf] = $leaves[$leaf];
            }
        }
        foreach ($lossy as $leaf) {
            foreach ($leaf->texts as $text) {
                $leaf->kept .= isset($reported[spl_object_id($text)]) ? '' : $this->unescaped($text->value);
            }
        }
    }

    /**
     * `$value` without the backslashes and blanks that its spelling can add.
     */
    private function unescaped(string $value): string
    {
        return (string)preg_replace('/[\\\\\s]+/', '', $value);
    }

    /**
     * @return array{string, string} Two characters that `$source` does not hold.
     */
    private function unusedCharacters(string $source): array
    {
        $unused = [];
        for ($code = self::FIRST_PRIVATE; !isset($unused[1]); $code++) {
            $character = (string)mb_chr($code, 'UTF-8');
            if (!str_contains($source, $character)) {
                $unused[] = $character;
            }
        }

        return [$unused[0], $unused[1]];
    }

    /**
     * `$value` with both `$marks` for every backtick, the second for the backslash of its escape. Characters that are no
     * markup leave the escapes of the other characters as they are without a span. A backslash before a backtick is
     * written as two.
     *
     * @param string $value
     * @param array{string, string} $marks
     * @param bool $beforeTick Whether a backtick follows `$value`.
     */
    private function marked(string $value, array $marks, bool $beforeTick): string
    {
        $head = $beforeTick ? $value : rtrim($value, Atom::ESCAPE);
        // Possessive: a run before another character is read once.
        $parts = (array)preg_split('/(\\\\++)(?:(?=`|$)|(*SKIP)(*F))/D', $head, -1, PREG_SPLIT_DELIM_CAPTURE);
        $marked = '';
        foreach ($parts as $at => $part) {
            $marked .= $at % 2 === 1 ? str_repeat($marks[1], 2 * strlen((string)$part)) : $part;
        }

        return str_replace(Atom::TICK, $marks[1] . $marks[0], $marked) . substr($value, strlen($head));
    }

    /**
     * How many reports of nodes and of fields other than a value, which an escape must not add to, stand in each leaf. The
     * empty path holds all of them.
     *
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     *
     * @return array<string, int>
     */
    private function otherLosses(array $leaves, WriteResult $written): array
    {
        $counts = ['' => 0];
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            if ($entry->knownCode() !== DiagnosticCode::StructureUnspellable && str_ends_with($path, '/value')) {
                continue;
            }
            $counts['']++;
            $leaf = $this->leafPath($leaves, $path);
            if ($leaf !== null) {
                $counts[$leaf] = ($counts[$leaf] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
