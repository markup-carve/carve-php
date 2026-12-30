<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\AuthoredSlots;
use WeakMap;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteCandidateAndSourceRules
{
    use WriteCandidatePlans;

    /**
     * The classes of `PAIRED_INLINES`.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, true>
     */
    private const PAIRED_CLASSES = [
        Superscript::class => true, Subscript::class => true, Emphasis::class => true,
        Strong::class => true, Underline::class => true, Strike::class => true,
        Highlight::class => true, Insert::class => true, Delete::class => true,
        Link::class => true, Span::class => true, InlineFootnote::class => true,
        InlineExtension::class => true,
    ];

    /**
     * The only classes that can give a list `listHasRoundRisk()` or a text an outer mark: the paired inlines, the other
     * kind of `BRACKETED_KINDS`, and a comment.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, true>
     */
    private const RISK_CLASSES = self::PAIRED_CLASSES + [Image::class => true, Comment::class => true];

    /**
     * The answers of `hasRoundRisk()`: the document and then its groups ask for a block, and a node never changes.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, bool>|null
     */
    private ?WeakMap $roundRisks = null;

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_BLOCK_EXTENSION_INLINE_EXTENSION = [NodeType::BlockExtension, NodeType::InlineExtension];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_UNDERLINE_EMPHASIS = [NodeType::Underline, NodeType::Emphasis];

    /**
     * @param string $source
     * @param string $treePrint
     * @param array<string, mixed> $options
     * @param bool $keep Keep a long source's read-back, which the next step reads again.
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $read The read-back of the source, when the caller has it.
     */
    private function readsBack(string $source, string $treePrint, array $options, bool $keep = false, ?Document $read = null): bool
    {
        if (isset($options['extensions'])) {
            return $this->compare->print($read ?? $this->compare->unpositioned($source, $options)) === $treePrint;
        }
        $round = $this->compare->memoActive();
        $known = $this->readPrints[$source] ?? null;
        if ($known !== null && ($known[1] === $round || !$known[2])) {
            return $known[0] === $treePrint;
        }
        $read ??= $round ? $this->compare->read($source, $options, $keep, printed: true) : $this->compare->unpositioned($source);
        $print = $this->compare->print($read);
        if ($this->readPrints !== null) {
            $this->keepReadPrint($source, [$print, $round, $this->hasTableCell($read)]);
        }

        return $print === $treePrint;
    }

    /**
     * @param string $source
     * @param array{string, bool, bool} $entry
     */
    private function keepReadPrint(string $source, array $entry): void
    {
        if (strlen($source) > self::READ_PRINT_BYTES) {
            return;
        }
        $prints = $this->readPrints ?? [];
        unset($prints[$source]);
        $prints[$source] = $entry;
        $bytes = 0;
        foreach (array_reverse(array_keys($prints)) as $kept) {
            $bytes += strlen((string)$kept);
            if ($bytes > self::READ_PRINT_BYTES) {
                unset($prints[$kept]);
            }
        }
        $this->readPrints = $prints;
    }

    private function hasTableCell(Node $node): bool
    {
        if ($node instanceof TableCell) {
            return true;
        }
        $children = $node->children ?? null;
        foreach (is_array($children) ? $children : [] as $child) {
            if ($child instanceof Node && $this->hasTableCell($child)) {
                return true;
            }
        }
        $caption = $node->caption ?? null;

        return $caption instanceof Node && $this->hasTableCell($caption);
    }

    /**
     * The recorded `sourceFormat` of each table by path; none under `normalize` (C2-W-127).
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     *
     * @return array<string, \MarkupCarve\Carve\Layout\SourceFormat>
     */
    private function tableFormats(?Layout $layout, array $options): array
    {
        if (($options['normalize'] ?? false) === true) {
            return [];
        }
        $formats = [];
        foreach ($this->facts($layout) as $path => $entry) {
            if ($entry->sourceFormat !== null) {
                $formats[$path] = $entry->sourceFormat;
            }
        }

        return $formats;
    }

    /**
     * Whether a string field of the tree that the writer spells holds ASCII punctuation.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    private function hasPunctuation(Node $tree): bool
    {
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            foreach ($this->nodeRead->fields($node) as $key => $value) {
                if (is_object($value) || is_array($value)) {
                    $pending[] = $value;
                } elseif (!isset(self::NO_SPELLING[$key]) && is_string($value) && strpbrk($value, self::PUNCTUATION) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Neighboring paired inlines can read each other's delimiters after their local writes, and only a pass braces a span
     * whose text holds its mark. Only those groups need a whole-group read-back on top of the local writer.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    private function hasRoundRisk(Node $tree): bool
    {
        $this->roundRisks ??= new WeakMap();

        return $this->roundRisks[$tree] ??= $this->walkedRoundRisk($tree);
    }

    /**
     * `readonlyRoundRisk()` or `textHoldsOuterMark()` outside any span, in one walk that asks them only for a list with
     * one of `RISK_CLASSES`.
     */
    private function walkedRoundRisk(Node $tree): bool
    {
        if (isset(self::RISK_CLASSES[$tree::class])) {
            return $this->nodeHasRoundRisk($tree, false, false) || $this->textHoldsOuterMark($tree, '');
        }
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            foreach ($this->nodeRead->heldLists($node) as $nodes) {
                // Queued only when the list has no such class: the two checks walk everything below it.
                $inner = [];
                foreach ($nodes as $held) {
                    if (isset(self::RISK_CLASSES[$held::class])) {
                        if ($this->listHasRoundRisk($node, $nodes, false, false) || $this->listHoldsOuterMark($nodes, '')) {
                            return true;
                        }

                        continue 2;
                    }
                    if (!$held instanceof ReadonlyText) {
                        $inner[] = $held;
                    }
                }
                foreach ($inner as $held) {
                    if (!$node instanceof Document || !$held instanceof BlockContent) {
                        $pending[] = $held;
                    } elseif ($this->hasRoundRisk($held)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $open
     */
    private function listHoldsOuterMark(array $nodes, string $open): bool
    {
        foreach ($nodes as $node) {
            if (($open !== '' || !$node instanceof ReadonlyText) && $this->textHoldsOuterMark($node, $open)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $open The bare marks of the spans around the node.
     */
    private function textHoldsOuterMark(Node $node, string $open): bool
    {
        if ($node instanceof ReadonlyText) {
            return $open !== '' && strpbrk($node->value, $open) !== false;
        }
        if ($open === '' && ($this->roundRisks[$node] ?? null) === false) {
            return false;
        }
        // Brackets keep a mark in their content from the spans around them.
        $open = in_array($node->type(), Position::BRACKETED_KINDS, true) ? '' : $open . (Marks::BARE[$node->type()->value] ?? '');
        foreach ($this->nodeRead->heldLists($node) as $nodes) {
            if ($this->listHoldsOuterMark($nodes, $open)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-161: the written lines with every plus form escaped. A group write leaves a plus form to the comparison, as
     * carve-js does (C2-W-088).
     *
     * @param array<string> $lines
     * @param array<string, DecodedValue> $options
     *
     * @return array<string>
     */
    private function plusFreeLines(array $lines, array $options): array
    {
        if (($options['__group'] ?? false) === true) {
            return $lines;
        }
        $lines = array_values($lines);
        $escaped = (new PlusFree($lines))->escaped();
        $this->plusEscaped = $this->plusEscaped || $escaped !== $lines;

        return $escaped;
    }

    /**
     * Runs `$write` and tells whether a write in it escaped a plus form: that local write is no bare form, so Stage B
     * decides its group (C2-W-088).
     *
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return array{T, bool}
     */
    private function tracingPlusEscapes(Closure $write): array
    {
        $outer = $this->plusEscaped;
        $this->plusEscaped = false;
        try {
            return [$write(), $this->plusEscaped];
        } finally {
            $this->plusEscaped = $outer;
        }
    }

    /**
     * The first round's bare result when a nested link's surrounding brackets need no repair.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $treePrint
     * @param string $localSource
     * @param array{string, bool|null}|null $known The bare form already written, and whether it reads back where known.
     */
    private function bareNestedLink(
        Node $tree,
        ?Layout $layout,
        array $options,
        string $treePrint,
        string $localSource,
        ?array $known = null,
    ): ?WriteResult {
        if (!str_contains($localSource, '\\[') || !$this->hasNestedLink($tree)) {
            return null;
        }
        $bareSource = $known[0] ?? $this->bareSource($tree, $layout, $options, []);
        $holds = $known[1] ?? $this->readsBack($bareSource, $treePrint, $options);

        return $holds ? new WriteResult($bareSource, []) : null;
    }

    /**
     * C2-I-051, C2-I-057: whether a text beside emphasis or strong holds a pair mark or a brace, which may pair with
     * the bare spelling of that span.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function hasPairMarkRisk(Node $node): bool
    {
        [$paired, $marked] = $this->pairMarkFacts($node);

        return $paired && $marked;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return array{bool, bool} Whether the node holds emphasis or strong, and a text with `/`, `*` or `{`.
     */
    private function pairMarkFacts(Node $node): array
    {
        if ($node instanceof ReadonlyText) {
            return [false, strpbrk($node->value, Marks::BARE_MARKS . '{') !== false];
        }
        $paired = isset(self::PAIRED_CLOSERS[$node->type()->value]);
        $marked = false;
        /** @var array<int, \MarkupCarve\Carve\Ast\Node> $children */
        $children = $node->children ?? [];
        foreach ($children as $child) {
            [$p, $m] = $this->pairMarkFacts($child);
            $paired = $paired || $p;
            $marked = $marked || $m;
            if ($paired && $marked) {
                break;
            }
        }

        return [$paired, $marked];
    }

    /**
     * C2-I-043: a braced opener of a span's own mark in its text takes the closer of the span, even one directly behind
     * it, which the local write does not decide. Inside emphasis or strong, a braced opener of either pair mark may
     * also take a closer the bare form of the pair spells (C2-I-057).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $closers The marks of the spans around the node.
     */
    private function hasBracedCloserRisk(Node $node, string $closers = ''): bool
    {
        if ($closers !== '' && $node instanceof ReadonlyText) {
            return $this->bracedCloserInText($node->value, $closers);
        }
        $type = $node->type();
        if ($closers !== '' && $type === NodeType::Text) {
            return $this->bracedCloserInText($this->nodeRead->value($node), $closers);
        }
        if ($this->opensAttributeKey($node)) {
            return true;
        }
        $name = $type->value ?? '';
        if (isset(self::BRACED_CLOSERS[$name])) {
            $closers .= self::BRACED_CLOSERS[$name];
        } elseif (isset(self::PAIRED_CLOSERS[$name])) {
            $closers .= Marks::BARE_MARKS;
        }
        /** @var array<int, \MarkupCarve\Carve\Ast\Node> $children */
        $children = $this->nodeRead->childList($node);
        foreach ($children as $child) {
            if ($this->hasBracedCloserRisk($child, $closers)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a brace in the text is followed by one of the closers of the spans around it.
     */
    private function bracedCloserInText(string $value, string $closers): bool
    {
        for ($at = strpos($value, Marks::LBRACE); $at !== false; $at = strpos($value, Marks::LBRACE, $at + 1)) {
            if ($at + 1 < strlen($value) && str_contains($closers, $value[$at + 1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-125, case nine: the braced spelling `{_` of a span whose text starts with key characters and `=` can read
     * as an attribute block (C2-I-043), which only the plan escapes.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function opensAttributeKey(Node $node): bool
    {
        if (!in_array($this->nodeRead->kind($node), self::KINDS_UNDERLINE_EMPHASIS, true)) {
            return false;
        }
        $first = $this->nodeRead->childList($node)[0] ?? null;
        $value = $this->nodeRead->is($first, NodeType::Text)
            ? $this->nodeRead->value($first) : '';

        return ($value[strspn($value, Tables::ATTR_KEY_REST)] ?? '') === Marks::ATTRIBUTE_SEPARATOR;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $pairedBefore
     * @param bool $bracketedBefore
     */
    private function nodeHasRoundRisk(Node $node, bool $pairedBefore, bool $bracketedBefore): bool
    {
        return $this->readonlyRoundRisk($node, $pairedBefore, $bracketedBefore);
    }

    /**
     * `nodeHasRoundRisk()` of a readonly node.
     */
    private function readonlyRoundRisk(Node $node, bool $pairedBefore, bool $bracketedBefore): bool
    {
        if ($node instanceof ReadonlyText) {
            return $pairedBefore && !$bracketedBefore && strpbrk($node->value, Position::CROSSING_OPENERS) !== false;
        }
        foreach ($this->nodeRead->heldLists($node) as $nodes) {
            if ($this->listHasRoundRisk($node, $nodes, $pairedBefore, $bracketedBefore)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children The nodes of one of its fields.
     * @param bool $pairedBefore
     * @param bool $bracketedBefore
     */
    private function listHasRoundRisk(Node $node, array $children, bool $pairedBefore, bool $bracketedBefore): bool
    {
        $paired = 0;
        $previous = null;
        foreach ($children as $child) {
            // A brace before a pair can change the pair's first form in the Stage B comparison.
            if (
                $previous instanceof ReadonlyText && str_ends_with($previous->value, Marks::LBRACE)
                && ($child instanceof Emphasis || $child instanceof Strong)
            ) {
                return true;
            }
            if (isset(self::PAIRED_CLASSES[$child::class])) {
                $paired++;
                if ($paired >= 2) {
                    break;
                }
            }
            // An import keeps the space after a comment in the source as an empty text, which reads back as none.
            if ($previous instanceof Comment && $child instanceof ReadonlyText && $child->value === '') {
                return true;
            }
            $previous = $child;
        }
        $pairedHere = $pairedBefore || $paired >= 2;
        $bracketed = $bracketedBefore || in_array($node->type(), Position::BRACKETED_KINDS, true);
        $textsAtRisk = $pairedHere && !$bracketed;
        foreach ($children as $child) {
            if (($textsAtRisk || !$child instanceof ReadonlyText) && $this->readonlyRoundRisk($child, $pairedHere, $bracketed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The source of `bareCandidate()`, without the marked write that maps its positions.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    public function bareSource(
        Node $tree,
        ?Layout $layout,
        array $options,
        array $escapes,
        ?ReadbackScope $scope = null,
    ): string {
        $active = $this->text->group->active();
        $write = function () use ($tree, $layout, $options, $escapes, $active, $scope): array {
            $trace = new RepairTrace($escapes, false);
            $source = $this->writeInternal($tree, $layout, $options, $trace, $scope)->source;

            return [$active ? [$source, $this->text->group->diverged()] : $source, $trace->repaired];
        };
        $written = $this->remembered('bare', [$tree, $layout, $options, $escapes, $scope], $write);
        if (!is_array($written)) {
            return $written;
        }
        // A kept group write takes its branches again.
        if ($written[1]) {
            $this->text->group->diverge();
        }

        return $written[0];
    }

    /**
     * `$this->plan->remember()` for a traced write, except while the writes of a check are recorded. The flag of the
     * write is the `$bareRepaired` it leaves.
     *
     * @template T
     *
     * @param string $kind
     * @param array<mixed> $inputs The tree, layout, options and escapes the write reads.
     * @param \Closure(): array{T, bool} $write
     *
     * @return T
     */
    private function remembered(string $kind, array $inputs, Closure $write): mixed
    {
        $inputs[] = $this->bareRepaired;
        $inputs[] = $this->text->group->active();
        [$result, $this->bareRepaired] = $this->captured !== null ? $write() : $this->plan->remember($kind, $inputs, $write);

        return $result;
    }

    /**
     * `ControlLines::keepAbove()`, loaded only for a written control comment.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function keptAbove(string $source, ?Layout $layout, State $w): string
    {
        if (!str_contains($source, 'carve-lint-disable-next-line')) {
            return $source;
        }

        return ControlLines::keepAbove($source, ControlLines::source($layout), $w->extensions);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\RepairTrace|null $trace
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    private function writeInternal(
        Node $tree,
        ?Layout $layout,
        array $options,
        ?RepairTrace $trace,
        ?ReadbackScope $scope = null,
    ): WriteResult {
        $w = new State(
            $this->facts($layout),
            ($options['alignTables'] ?? false) === true,
            ($options['normalize'] ?? false) === true,
            $this->text,
            $this->compare,
            laterGroup: isset($options['__laterGroup']),
        );
        $w->plan = $this->planFrom($options);
        $w->planMode = $w->plan !== null;
        $this->applyGroupOptions($w, $options);
        $w->caseEightLinks = array_fill_keys(array_filter(
            is_array($options['__caseEight'] ?? null) ? $options['__caseEight'] : [],
            is_string(...),
        ), true);
        $w->repairTrace = $trace;
        $w->authoredSource = $layout?->source !== null;
        $w->authoredLayout = $layout;
        $w->sourceMatchesTree = $this->sourceMatchesLayout($layout);
        $keepRanges = $this->takeKeepRanges();
        $w->recordGroups = $this->recordsGroups($keepRanges);
        $w->extensions = is_array($options['extensions'] ?? null) ? $options['extensions'] : [];
        $scope = $this->definitionScope($options, $scope);
        $w->labels = $scope->linkKeys;
        $w->abbreviations = $scope->abbreviations;
        $children = $this->nodeRead->childList($tree);
        $this->collect($children, $w);
        if ($tree instanceof Document) {
            $this->rootLosses($tree, $w);
        }
        (new FieldLossScan($w))->scan($children);
        $w->beginRepairDocument($children);
        (new Blocks($w))->blocks($children, '/children', '');
        $this->lineLosses($children, $w);
        $this->finishDocument($w);
        if ($w->lines === []) {
            return new WriteResult($children === [] ? "\n" : '', $w->losses);
        }
        HeapPages::release();
        $w->lines = $this->plusFreeLines($w->lines, $options);
        $source = implode("\n", $w->lines) . "\n";
        $joined = $source;
        $source = $this->keptAbove($source, $layout, $w);
        // C2-W-099: a first block that would read as another tree on line 1 stands below one blank line.
        if (($options['__group'] ?? false) !== true) {
            $source = $this->blankFirst($source, $children[0] ?? null);
        }
        $this->record($w, $joined, $source);
        $this->keepRanges($keepRanges, $w, $joined, $source);

        return new WriteResult($source, $w->losses);
    }

    /**
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    private function definitionScope(array $options, ?ReadbackScope $scope): ReadbackScope
    {
        if ($scope !== null) {
            return $scope;
        }
        $keys = [];
        foreach (is_array($options['linkKeys'] ?? null) ? $options['linkKeys'] : [] as $key => $_) {
            if (is_string($key)) {
                $keys[$key] = true;
            }
        }

        return new ReadbackScope($keys, [], false);
    }

    private function sourceMatchesLayout(?Layout $layout): bool
    {
        return $this->sourceForWrite !== null && $this->sourceForWrite === $this->text->layoutBytes($layout);
    }

    private function finishDocument(State $w): void
    {
        $w->repairTrace?->recordFragments($w);
        while ($w->lines !== [] && end($w->lines) === '') {
            array_pop($w->lines);
        }
    }

    /**
     * C2-W-099: a first block that would read as another tree on line 1 stands below one blank line. A text U+FEFF is
     * a byte order mark only at byte zero, so it stands there too.
     */
    private function blankFirst(string $source, ?Node $first): string
    {
        return $this->needsFirstBlank($source, $first) ? "\n" . $source : $source;
    }

    private function needsFirstBlank(string $source, ?Node $first): bool
    {
        $opener = LineShapes::frontmatter($source, 0, (int)strpos($source, "\n")) !== null;

        return ($opener && !$this->nodeRead->is($first, NodeType::Frontmatter)) || str_starts_with($source, "\u{FEFF}");
    }

    /**
     * @param array<string, mixed> $options
     */
    private function planFrom(array $options): ?Plan
    {
        $plan = $options['__plan'] ?? null;

        return $plan instanceof Plan ? $plan : null;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<string, DecodedValue> $options
     *
     * @throws \LogicException
     */
    private function applyGroupOptions(State $w, array $options): void
    {
        $slots = $options['__authoredSlots'] ?? null;
        if ($slots !== null && !$slots instanceof AuthoredSlots) {
            throw new LogicException('Expected authored slots for the group rewrite.');
        }
        $w->authoredSlots = $slots;
        $forms = [];
        foreach (is_array($options['__checkForms'] ?? null) ? $options['__checkForms'] : [] as $path => $form) {
            if (is_string($path) && is_bool($form)) {
                $forms[$path] = $form;
            }
        }

        $w->checkForms = $forms;
    }

    /**
     * C2-W-016, C2-W-117: the losses of blank lines and line-end carriage returns. A traced write reports none: only
     * its source is read.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function lineLosses(array $children, State $w): void
    {
        if ($w->repairTrace !== null) {
            return;
        }
        BlankLines::lose($children, '/children', $w);
        $w->loseLineEndCarriageReturns();
    }

    /**
     * The flag `firstWrite()` set for this write, cleared so that a write nested in it keeps no ranges.
     */
    private function takeKeepRanges(): bool
    {
        $keep = $this->keepLossyRanges;
        $this->keepLossyRanges = false;

        return $keep;
    }

    private function recordsGroups(bool $keepRanges): bool
    {
        return $keepRanges || $this->captured !== null;
    }

    /**
     * Keeps the source and group ranges of the write, and of one that reports a loss for `unspelledRepair()`.
     */
    private function keepRanges(bool $keep, State $w, string $joined, string $source): void
    {
        if (!$keep) {
            return;
        }
        $this->localRanges = [$source, $this->groupRanges($w, $joined, $source)];
        if ($w->losses !== []) {
            $this->lossyRanges = $this->localRanges;
        }
    }
}
