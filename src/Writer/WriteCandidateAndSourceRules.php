<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteCandidateAndSourceRules
{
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
     */
    private function readsBack(string $source, string $treePrint, array $options, bool $keep = false): bool
    {
        if (isset($options['extensions'])) {
            $parseOptions = ['extensions' => $options['extensions']];

            $parsed = TreeEncoder::decodedForWriter(Engine::parse($source, $parseOptions), kinds: true);

            return TreeEquality::fingerprint($parsed) === $treePrint;
        }
        $round = $this->compare->memoActive();
        $known = $this->readPrints[$source] ?? null;
        if ($known !== null && ($known[1] === $round || !$known[2])) {
            return $known[0] === $treePrint;
        }
        $read = $round ? $this->compare->read($source, $options, $keep) : $this->compare->unpositioned($source);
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
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function tableFormats(?array $layout, array $options): array
    {
        if (($options['normalize'] ?? false) === true) {
            return [];
        }
        $formats = [];
        foreach ($this->facts($layout) as $path => $entry) {
            if (isset($entry['sourceFormat'])) {
                $formats[$path] = $entry['sourceFormat'];
            }
        }

        return $formats;
    }

    /**
     * Whether a string field of the tree that the writer spells holds ASCII punctuation.
     *
     * @param array<mixed> $tree
     */
    private function hasPunctuation(array $tree): bool
    {
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $pending[] = $value;
                } elseif (!isset(self::NO_SPELLING[$key]) && is_string($value) && strpbrk($value, self::PUNCTUATION) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Neighboring paired inlines can read each other's delimiters after their local writes.
     * Only those groups need a whole-group read-back on top of the local writer.
     *
     * @param array<mixed> $tree
     */
    private function hasRoundRisk(array $tree): bool
    {
        return $this->nodeHasRoundRisk($tree, false, false);
    }

    /**
     * An extension may spell its source from its layout, which a bare core write does not preserve.
     *
     * @param array<mixed> $node
     */
    private function hasExtensionNode(array $node): bool
    {
        if (in_array($node['type'] ?? null, self::KINDS_BLOCK_EXTENSION_INLINE_EXTENSION, true)) {
            return true;
        }
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (is_array($child) && $this->hasExtensionNode($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first round's bare result when a nested link's surrounding brackets need no repair.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param string $treePrint
     * @param string $localSource
     * @param array{string, bool|null}|null $known The bare form already written, and whether it reads back where known.
     */
    private function bareNestedLink(
        array $tree,
        ?array $layout,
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
     * Whether a bracketed leaf contains a link inside another link. Its surrounding text can pair across that link.
     *
     * @param array<mixed> $node
     * @param bool $inLink
     */
    private function hasNestedLink(array $node, bool $inLink = false): bool
    {
        $link = ($node['type'] ?? null) === NodeType::Link;
        if ($link && $inLink) {
            return true;
        }
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (is_array($child) && $this->hasNestedLink($child, $inLink || $link)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-051, C2-I-057: whether a text beside emphasis or strong holds a pair mark or a brace, which may pair with
     * the bare spelling of that span.
     *
     * @param array<mixed> $node
     */
    private function hasPairMarkRisk(array $node): bool
    {
        [$paired, $marked] = $this->pairMarkFacts($node);

        return $paired && $marked;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array{bool, bool} Whether the node holds emphasis or strong, and a text with `/`, `*` or `{`.
     */
    private function pairMarkFacts(array $node): array
    {
        $type = (($node['type'] ?? null) instanceof NodeType ? $node['type'] : null);
        if ($type === NodeType::Text) {
            return [false, is_string($node['value'] ?? null) && strpbrk($node['value'], '/*{') !== false];
        }
        $paired = isset(self::PAIRED_CLOSERS[$type->value ?? '']);
        $marked = false;
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (!is_array($child)) {
                continue;
            }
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
     * @param array<mixed> $node
     * @param string $closers The marks of the spans around the node.
     */
    private function hasBracedCloserRisk(array $node, string $closers = ''): bool
    {
        $type = (($node['type'] ?? null) instanceof NodeType ? $node['type'] : null);
        if ($closers !== '' && $type === NodeType::Text) {
            return $this->bracedCloserInText(is_string($node['value'] ?? null) ? $node['value'] : '', $closers);
        }
        if ($this->opensAttributeKey($node)) {
            return true;
        }
        $name = $type->value ?? '';
        if (isset(self::BRACED_CLOSERS[$name])) {
            $closers .= self::BRACED_CLOSERS[$name];
        } elseif (isset(self::PAIRED_CLOSERS[$name])) {
            $closers .= '/*';
        }
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (is_array($child) && $this->hasBracedCloserRisk($child, $closers)) {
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
        for ($at = strpos($value, '{'); $at !== false; $at = strpos($value, '{', $at + 1)) {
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
     * @param array<mixed> $node
     */
    private function opensAttributeKey(array $node): bool
    {
        if (!in_array($node['type'] ?? null, self::KINDS_UNDERLINE_EMPHASIS, true)) {
            return false;
        }
        $first = is_array($node['children'] ?? null) ? $node['children'][0] ?? null : null;
        $value = is_array($first) && ($first['type'] ?? null) === NodeType::Text
            && is_string($first['value'] ?? null) ? $first['value'] : '';

        return ($value[strspn($value, Tables::ATTR_KEY_REST)] ?? '') === '=';
    }

    /**
     * @param array<mixed> $node
     * @param bool $pairedBefore
     * @param bool $bracketedBefore
     */
    private function nodeHasRoundRisk(array $node, bool $pairedBefore, bool $bracketedBefore): bool
    {
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        $paired = 0;
        foreach ($children as $child) {
            if (is_array($child) && in_array($child['type'] ?? null, self::PAIRED_INLINES, true)) {
                $paired++;
                if ($paired >= 2) {
                    break;
                }
            }
        }
        $pairedHere = $pairedBefore || $paired >= 2;
        $bracketed = $bracketedBefore || in_array($node['type'] ?? null, self::BRACKETED_INLINES, true);
        if (
            $pairedHere && !$bracketed && ($node['type'] ?? null) === NodeType::Text
            && is_string($node['value'] ?? null) && strpbrk($node['value'], '[`<{$:') !== false
        ) {
            return true;
        }
        foreach ($children as $child) {
            if (is_array($child) && $this->nodeHasRoundRisk($child, $pairedHere, $bracketed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The source of a bare candidate and its text and inline-node source positions for C2-W-088.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param bool $mark
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>
     * }
     */
    public function bareCandidate(
        array $tree,
        ?array $layout = null,
        array $options = [],
        array $escapes = [],
        bool $mark = true,
    ): array {
        if (is_string($tree['type'] ?? null)) {
            $tree = (new Kinds())->tree($tree);
        }
        if (!$mark) {
            $write = function () use ($tree, $layout, $options, $escapes): array {
                $trace = new RepairTrace($escapes, false);

                return [$trace->decode($this->writeInternal($tree, $layout, $options, $trace)->source), $this->bareRepaired];
            };

            return $this->remembered('decoded', [$tree, $layout, $options, $escapes], $write);
        }

        return $this->markedCandidate($tree, $layout, $options, $escapes, $this->bareSource($tree, $layout, $options, $escapes));
    }

    /**
     * A marked group candidate used only for its text and node ranges.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param array{string, bool}|null $known The bare source of these inputs and the repair flag its write left.
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes?: string,
     *     nodeTypes?: list<string>
     * }
     */
    public function rangeCandidate(array $tree, ?array $layout, array $options, array $escapes, ?array $known = null): array
    {
        if ($known !== null) {
            [$bare, $this->bareRepaired] = $known;
        } else {
            $bare = $this->bareSource($tree, $layout, $options, $escapes);
        }
        do {
            $marker = "\x01" . bin2hex(random_bytes(6)) . "\x03";
        } while (str_contains($bare, $marker));
        $trace = new RepairTrace($escapes, true, $marker, false);
        $result = $this->writeInternal($tree, $layout, $options, $trace);

        return RepairAlignment::onto($trace->decode($result->source), $bare);
    }

    /**
     * The source of `bareCandidate()`, without the marked write that maps its positions.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     */
    public function bareSource(array $tree, ?array $layout, array $options, array $escapes): string
    {
        $active = $this->text->group->active();
        $write = function () use ($tree, $layout, $options, $escapes, $active): array {
            $trace = new RepairTrace($escapes, false);
            $source = $this->writeInternal($tree, $layout, $options, $trace)->source;

            return [$active ? [$source, $this->text->group->diverged()] : $source, $trace->repaired];
        };
        $written = $this->remembered('bare', [$tree, $layout, $options, $escapes], $write);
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
     * The `$bareRepaired` the writes so far left, null while the writes of a check are recorded.
     */
    public function repairFlag(): ?bool
    {
        return $this->captured === null ? $this->bareRepaired : null;
    }

    public function restoreRepairFlag(bool $flag): void
    {
        $this->bareRepaired = $flag;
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
     * `bareCandidate()` of a bare source already written with these escapes.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $escapes
     * @param string $bare
     *
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>
     * }
     */
    public function markedCandidate(array $tree, ?array $layout, array $options, array $escapes, string $bare): array
    {
        $write = function () use ($tree, $layout, $options, $escapes, $bare): array {
            do {
                $marker = "\x01" . bin2hex(random_bytes(6)) . "\x03";
            } while (str_contains($bare, $marker));
            $trace = new RepairTrace($escapes, true, $marker);
            $result = $this->writeInternal($tree, $layout, $options, $trace);

            return [RepairAlignment::onto($trace->decode($result->source), $bare), $this->bareRepaired];
        };

        return $this->remembered('marked', [$tree, $layout, $options, $escapes, $bare], $write);
    }

    /**
     * `ControlLines::keepAbove()`, loaded only for a written control comment.
     *
     * @param string $source
     * @param array<mixed>|null $layout
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function keptAbove(string $source, ?array $layout, State $w): string
    {
        if (!str_contains($source, 'carve-lint-disable-next-line')) {
            return $source;
        }

        return ControlLines::keepAbove($source, ControlLines::source($layout), $w->extensions);
    }

    /**
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\RepairTrace|null $trace
     */
    private function writeInternal(array $tree, ?array $layout, array $options, ?RepairTrace $trace): WriteResult
    {
        $w = new State(
            $this->facts($layout),
            ($options['alignTables'] ?? false) === true,
            ($options['normalize'] ?? false) === true,
            $this->text,
            $this->compare,
        );
        $w->plan = $this->planFrom($options);
        $w->planMode = $this->planModeFrom($options, $w->plan);
        $w->planEscapes = $this->plannedEscapesFrom($options);
        $w->repairTrace = $trace;
        $w->authoredSource = isset($layout['source']);
        $keepRanges = $this->takeKeepRanges();
        $w->recordGroups = $this->recordsGroups($keepRanges);
        $w->extensions = is_array($options['extensions'] ?? null) ? $options['extensions'] : [];
        $w->labels = $this->linkKeys($options);
        $children = is_array($tree['children'] ?? null) ? $tree['children'] : [];
        $this->collect($children, $w);
        $this->rootLosses($tree, $w);
        $this->fieldLosses($children, '/children', $w);
        $w->beginRepairDocument($children);
        (new Blocks($w))->blocks($children, '/children', '');
        $this->lineLosses($children, $w);
        while ($w->lines !== [] && end($w->lines) === '') {
            array_pop($w->lines);
        }
        if ($w->lines === []) {
            return new WriteResult($children === [] ? "\n" : '', $w->losses);
        }
        HeapPages::release();
        $source = implode("\n", $w->lines) . "\n";
        $joined = $source;
        $source = $this->keptAbove($source, $layout, $w);
        // C2-W-099: a first block that would read as another tree on line 1 stands below one blank line.
        $first = is_array($children[0] ?? null) ? $children[0] : [];
        $opener = LineShapes::frontmatter($source, 0, (int)strpos($source, "\n")) !== null;
        if ($opener && ($first['type'] ?? null) !== NodeType::Frontmatter) {
            $source = "\n" . $source;
        }
        // A text U+FEFF is a byte order mark only at byte zero. Keep it behind one blank line there.
        if (str_starts_with($source, "\u{FEFF}")) {
            $source = "\n" . $source;
        }
        $this->record($w, $joined, $source);
        $this->keepRanges($keepRanges, $w, $joined, $source);

        return new WriteResult($source, $w->losses);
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
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\Plan|null $plan
     */
    private function planModeFrom(array $options, ?Plan $plan): bool
    {
        return ($options['__planMode'] ?? false) === true || $plan !== null;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, array<int, true>>
     */
    private function plannedEscapesFrom(array $options): array
    {
        $given = $options['__planEscapes'] ?? null;
        if (!is_array($given)) {
            return [];
        }
        $escapes = [];
        foreach ($given as $path => $offsets) {
            if (!is_string($path) || !is_array($offsets)) {
                continue;
            }
            foreach ($offsets as $at => $asked) {
                if (is_int($at) && $asked === true) {
                    $escapes[$path][$at] = true;
                }
            }
        }

        return $escapes;
    }

    /**
     * One planned group write: model its leaf sources, apply the ordered escape decisions, and check the final tree.
     * A plan without a decision leaves the caller's repair state unchanged.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     */
    private function planCandidate(array $tree, ?array $layout, array $options): ?WriteResult
    {
        $nodes = is_array($tree['children'] ?? null) ? $tree['children'] : [];
        if (count($nodes) !== 1) {
            return null;
        }
        $plan = new Plan();
        PlanPlaces::note($plan, $nodes, '/children', true);
        if ($plan->undecided !== null) {
            return null;
        }
        $first = $this->writeInternal($tree, $layout, $options + ['__plan' => $plan], null);
        if (PlanReason::forGroup($plan, $nodes, '/children', $first) !== null || $plan->respell !== []) {
            return null;
        }
        if ($plan->escapes !== [] && !RepairPlanner::settlesKinds($tree, $plan->escapes)) {
            return null;
        }
        if (Text::treePairOpeners($tree, $plan->escapes) !== []) {
            return null;
        }
        $source = $plan->escapes === [] ? $first
            : $this->writeInternal($tree, $layout, $options + [
                '__planMode' => true,
                '__planEscapes' => $plan->escapes,
            ], null);
        if ($source->diagnostics !== []) {
            return null;
        }
        $expected = $this->trimmedPrint($tree, $layout, $options);

        return $this->readsBack($source->source, $expected, $options) ? $source : null;
    }

    /**
     * C2-W-016, C2-W-117: the losses of blank lines and line-end carriage returns. A traced write reports none: only
     * its source is read.
     *
     * @param array<mixed> $children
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
     * Keeps the source and group ranges of a write that reports a loss, for `unspelledRepair()`.
     */
    private function keepRanges(bool $keep, State $w, string $joined, string $source): void
    {
        if ($keep && $w->losses !== []) {
            $this->lossyRanges = [$source, $this->groupRanges($w, $joined, $source)];
        }
    }
}
