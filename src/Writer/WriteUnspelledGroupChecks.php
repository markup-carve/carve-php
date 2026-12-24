<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\BlankCrLines;
use MarkupCarve\Carve\Writer\Check\Counter;
use MarkupCarve\Carve\Writer\Check\GroupPassMemo;
use MarkupCarve\Carve\Writer\Check\Node as CheckNode;
use MarkupCarve\Carve\Writer\Check\PlanWhy;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteUnspelledGroupChecks
{
    /**
     * carve-js `writeDocument` for a tree whose only losses have no spelling: each group goes through `Check\Passes`,
     * which loses those nodes as it writes them, and reports what the passes lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result The local write.
     * @param array<string, mixed> $marked The paths of its escapes and decisions.
     */
    private function unspelledRepair(
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        array $marked,
    ): WriteResult {
        [$source, $ranges] = $this->lossyRanges ?? ['', null];
        $kept = $source === $result->source && is_array($ranges) && $ranges !== []
            ? $this->unspelledKept($tree, $layout, $options, $result, $marked, $ranges) : null;
        if ($kept !== null) {
            if (count($kept) === count($ranges)) {
                return $result;
            }
            $losses = [];
            [$source] = $this->passesRepair($tree, $layout, $options, $losses, null, [$source, $ranges, $kept]);

            return new WriteResult(
                $source,
                [...$this->keptLosses($result, $ranges, $kept), ...$this->lossDiagnostics($losses)],
            );
        }
        $losses = [];
        [$source] = $this->passesRepair($tree, $layout, $options, $losses, [$result, $marked]);

        return new WriteResult($source, $this->lossDiagnostics($losses));
    }

    /**
     * The diagnostics of the losses `Check\Passes` logged.
     *
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $losses
     * @param array<string, array<int>> $removed
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lossDiagnostics(array $losses, array $removed = []): array
    {
        $paths = $removed === [] ? null : new SuppliedLossPaths($removed);
        $diagnostics = [];
        foreach ($losses as [$node, $field]) {
            $type = $node->type;
            $path = $paths?->of($node->path) ?? $node->path;
            $diagnostics[] = $field === null
                ? new Diagnostic(
                    new RecordCode(
                        'structure-unspellable',
                    ),
                    Severity::Warning,
                    Channel::RenderLoss,
                    "Carve source cannot spell a $type node here",
                    $path,
                )
                : new Diagnostic(
                    new RecordCode(
                        'field-unspellable',
                    ),
                    Severity::Warning,
                    Channel::RenderLoss,
                    $field === 'key' ? "Carve source cannot spell the field key of a $type node here"
                        : "Carve source cannot spell the $field field of a $type node here",
                    // The field is a step of the path only where the node holds it.
                    array_key_exists($field, $node->fieldMap()) || $node->hasSlot($field) ? $path . '/' . $field : $path,
                );
        }

        return $diagnostics;
    }

    /**
     * C2-A-175: the groups, by first block, that keep their local form beside a lost ruby or small caps, as the passes
     * would write them. The local write left no decision to the read-back and took no escape or decision in them
     * (`$marked`), alone the form does not open on a line a document start reads otherwise (C2-W-099), each block is
     * `plain()` or a heading, and no lost node touches a bracket a repair could read through it (carve-js
     * `writtenInlines`). Where its text is not inert, the group also places no pair escape (C2-W-146) and reads back
     * from the local source. Null where a marked path is outside a top-level block.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result The local write.
     * @param array<string, mixed> $marked
     * @param array<int, array{int, int, int, int, bool}> $ranges Its group ranges.
     *
     * @return array<int, true>|null
     */
    private function unspelledKept(
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        array $marked,
        array $ranges,
    ): ?array {
        $children = $this->nodeRead->childList($tree);
        $lost = $this->lostBlocks($result);
        $skip = [];
        if (
            $layout !== null || isset($options['extensions']) || $this->inGroups || !array_is_list($children)
            || $lost === null || !$this->markedBlocks($skip, array_keys($marked))
        ) {
            return null;
        }
        $kept = [];
        $checked = [];
        foreach ($ranges as [$first, $last, $start, $end, $undecided]) {
            $shape = $undecided || $this->opensOtherwiseAlone($result->source, $start, $end)
                ? null : $this->groupShape($children, $skip, $first, $last);
            if ($shape === 0) {
                $kept[$first] = true;
            } elseif ($shape === self::SHAPE_TEXT) {
                $checked[] = [$first, $last];
            }
        }

        return $checked === [] ? $kept : $kept + $this->readBackKept($children, $lost, $checked, $result->source, $options);
    }

    /**
     * The OR of `keptShape()` over the blocks `$first` to `$last`, null where one of them is skipped.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, true> $skip
     * @param int $last
     * @param int $first
     */
    private function groupShape(array $children, array $skip, int $first, int $last): ?int
    {
        $shape = 0;
        for ($i = $first; $i <= $last; $i++) {
            $child = $children[$i] ?? null;
            if (isset($skip[$i]) || (!$child instanceof Node)) {
                return null;
            }
            $shape |= $this->keptShape($child, false);
        }

        return $shape;
    }

    /**
     * Of the groups `$checked`, those that place no pair escape (C2-W-146) and read back from the local source `$source`,
     * a lost node read as its written content.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, true> $lost
     * @param list<array{int, int}> $checked
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<int, true>
     */
    private function readBackKept(array $children, array $lost, array $checked, string $source, array $options): array
    {
        $read = $this->readDocument($source, $options);
        if (count($this->nodeRead->childList($read)) !== count($children)) {
            return [];
        }
        $readParts = RepairPlanner::readPrints($read)[1];
        $kept = [];
        foreach ($checked as [$first, $last]) {
            $blocks = array_slice($children, $first, $last - $first + 1);
            if (Text::treePairOpeners($this->nodeRead->document($blocks), []) !== []) {
                continue;
            }
            for ($i = $first; $i <= $last; $i++) {
                $block = $children[$i];
                $print = RepairPlanner::readPrints(
                    $this->nodeRead->document([isset($lost[$i]) ? $this->lostContentRead($block) : $block]),
                )[1]['/children/0'] ?? null;
                if ($print === null || $print !== ($readParts['/children/' . $i] ?? null)) {
                    continue 2;
                }
            }
            $kept[$first] = true;
        }

        return $kept;
    }

    /**
     * Whether the form from `$start` to `$end`, written alone, opens on a line the writer moves below a blank line at a
     * document start (C2-W-099).
     */
    private function opensOtherwiseAlone(string $source, int $start, int $end): bool
    {
        $byte = $source[$start] ?? '';
        if ($byte !== Shape::HYPHEN && !isset(Position::METADATA_EXTRA[$byte]) && $byte !== "\xEF") {
            return false;
        }
        $form = substr($source, $start, $end - $start);
        $line = strpos($form, "\n");

        return str_starts_with($form, "\u{FEFF}")
            || LineShapes::frontmatter($form, 0, $line === false ? strlen($form) : $line) !== null;
    }

    /**
     * The shape of a node for `unspelledKept()`: `SHAPE_TYPE` where a node is not of the `PLAIN` types, a heading, a
     * ruby or small caps, or carries an id, caption or note key; `SHAPE_TEXT` where a text is not inert; and
     * `SHAPE_BRACKET` where a ruby or small caps stands in a bracketed node, holds a bracket or touches one.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $bracketed Whether `$node` stands in a bracketed node.
     */
    private function keptShape(Node $node, bool $bracketed): int
    {
        $type = $this->nodeRead->kind($node);
        if ($type === NodeType::Ruby || $type === NodeType::SmallCaps) {
            $shape = $bracketed || $this->holdsBracket($node) ? self::SHAPE_BRACKET : 0;
            foreach ($this->contentParts($node) as $part) {
                $shape |= $this->inlinesShape($part, true);
            }

            return $shape;
        }
        if ($type !== NodeType::Heading && $this->notPlainNode($node)) {
            return self::SHAPE_TYPE;
        }

        return $this->nodeRead->has($node, 'children')
            ? $this->inlinesShape($this->nodeRead->children($node), $bracketed || in_array($type, Position::BRACKETED_KINDS, true))
            : 0;
    }

    /**
     * Whether a node is not of the `PLAIN` types or carries an id, caption or note key.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function notPlainNode(Node $node): bool
    {
        $type = $this->nodeRead->kind($node);

        return !$type instanceof NodeType || !isset(self::PLAIN[$type->value]) || $this->nodeRead->attrId($node) !== null
            || $this->nodeRead->has($node, 'caption') || $this->nodeRead->has($node, 'longDescription')
            || ($this->nodeRead->has($node, 'key') && ($this->nodeRead->string($node, 'namespace')) === 'footnote');
    }

    /**
     * `keptShape()` of a list of nodes. A text is inert where it is words of letters, digits, periods and commas
     * between single spaces, with no space at the edge of a line and no line opening on what could be a list marker.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node>|null $nodes
     * @param bool $bracketed
     */
    private function inlinesShape(?array $nodes, bool $bracketed): int
    {
        if (!is_array($nodes)) {
            return self::SHAPE_TYPE;
        }
        $shape = 0;
        $opens = true;
        foreach ($nodes as $k => $child) {
            $type = $this->nodeRead->kind($child);
            if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $opens = true;

                continue;
            }
            $shape |= $type === NodeType::Text
                ? $shape & self::SHAPE_TEXT ?: $this->textShape($this->nodeRead->string($child, 'value'), $nodes, $k, $opens)
                : $this->inlineShape($child, $nodes, $k, $bracketed);
            $opens = false;
        }

        return $shape;
    }

    /**
     * `keptShape()` of the node at `$k` of `$nodes`, which is no text or break.
     *
     * @param \MarkupCarve\Carve\Ast\Node $child
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $bracketed
     * @param string|int $k
     */
    private function inlineShape(Node $child, array $nodes, string|int $k, bool $bracketed): int
    {
        $type = $this->nodeRead->kind($child);
        if ($type === NodeType::Ruby || $type === NodeType::SmallCaps) {
            $touches = $this->touchesBracket($nodes[(int)$k - 1] ?? null, false)
                || $this->touchesBracket($nodes[(int)$k + 1] ?? null, true);

            return ($touches ? self::SHAPE_BRACKET : 0) | $this->keptShape($child, $bracketed);
        }
        if ($type === NodeType::SmartPunctuation) {
            return self::SHAPE_TEXT;
        }
        if (
            !$type instanceof NodeType || !isset(self::PLAIN[$type->value])
            || (($this->nodeRead->has($child, 'attrs') || $this->nodeRead->has($child, 'caption')
                || $this->nodeRead->has($child, 'longDescription') || $this->nodeRead->has($child, 'key'))
            && $this->notPlainNode($child))
        ) {
            return self::SHAPE_TYPE;
        }

        return $this->nodeRead->has($child, 'children')
            ? $this->inlinesShape($this->nodeRead->children($child), $bracketed || in_array($type, Position::BRACKETED_KINDS, true))
            : 0;
    }

    /**
     * `SHAPE_TEXT` where the text `$value` at `$k` of `$nodes` is not inert, else 0.
     *
     * @param mixed $value
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $opens
     * @param string|int $k
     */
    private function textShape(mixed $value, array $nodes, string|int $k, bool $opens): int
    {
        if (
            !is_string($value) || ($opens && $this->markerLike($value))
            || (preg_match($opens ? self::INERT_OPENING : self::INERT_TEXT, $value) !== 1
            && preg_match($opens ? self::INERT_OPENING_UNICODE : self::INERT_TEXT_UNICODE, $value) !== 1)
        ) {
            return self::SHAPE_TEXT;
        }
        if ($value[-1] !== ' ') {
            return 0;
        }
        $next = $nodes[(int)$k + 1] ?? null;
        $next = $next instanceof Node ? $this->nodeRead->kind($next) : null;

        return $next === null || $next === NodeType::SoftBreak || $next === NodeType::HardBreak ? self::SHAPE_TEXT : 0;
    }

    /**
     * Whether a line opening on `$value` could open a list item: its first word is digits, one letter or roman numeral
     * letters before a period or comma.
     */
    private function markerLike(string $value): bool
    {
        $word = strcspn($value, ' ' . Shape::DOT . ',');
        if ($word === strlen($value) || $value[$word] === ' ') {
            return false;
        }

        return $word === 1 || strspn($value, Shape::DIGITS, 0, $word) === $word || strspn($value, Shape::ROMAN, 0, $word) === $word;
    }

    /**
     * Whether a sibling of a ruby or small caps is bracketed or has a bracket at the edge it touches.
     */
    private function touchesBracket(mixed $node, bool $after): bool
    {
        if (!$node instanceof Node) {
            return false;
        }
        $type = $this->nodeRead->kind($node);
        if (in_array($type, Position::BRACKETED_KINDS, true)) {
            return true;
        }
        $value = $type === NodeType::Text ? $this->nodeRead->value($node) : '';

        return $value !== '' && strpbrk($after ? $value[0] : $value[-1], '[](){}') !== false;
    }

    /**
     * Whether a string anywhere in `$node`, its ruby pairs included, holds a bracket, parenthesis or brace, or a node in
     * it is bracketed.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function holdsBracket(Node $node): bool
    {
        $type = $this->nodeRead->kind($node);
        if (
            ($this->nodeRead->string($node, 'value') !== null && strpbrk($this->nodeRead->string($node, 'value'), '[](){}') !== false)
            || in_array($type, Position::BRACKETED_KINDS, true)
        ) {
            return true;
        }
        foreach ($this->contentParts($node) as $part) {
            foreach ($part as $child) {
                if ($this->holdsBracket($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The inline lists of a node: its children, and the base and annotation of each ruby pair.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return list<array<int, \MarkupCarve\Carve\Ast\Node>>
     */
    private function contentParts(Node $node): array
    {
        $parts = $this->nodeRead->children($node) !== null ? [$this->nodeRead->children($node)] : [];
        foreach ($node instanceof Ruby ? $node->pairs : [] as $pair) {
            $parts[] = $this->nodeRead->nodes($pair, 'base') ?? [];
            $parts[] = $this->nodeRead->nodes($pair, 'annotation') ?? [];
        }

        return $parts;
    }

    /**
     * A block with each ruby read as its bases with their annotations in parentheses, and each small caps as its
     * children, adjacent texts joined, as its written form reads back (C2-A-175).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return \MarkupCarve\Carve\Ast\Node
     */
    private function lostContentRead(Node $node): Node
    {
        if ($this->nodeRead->children($node) === null) {
            return $node;
        }
        $joined = [];
        $text = null;
        $textValue = '';
        foreach ($this->lostContentInlines($this->nodeRead->children($node)) as $inline) {
            $inline = $this->lostContentRead($inline);
            $value = $this->nodeRead->is($inline, NodeType::Text)
                ? $this->nodeRead->string($inline, 'value') : null;
            if ($value !== null) {
                if ($text !== null) {
                    $value = $textValue . $value;
                    $inline = $this->nodeRead->withValue($inline, $value);
                }
                $text = $inline;
                $textValue = $value;

                continue;
            }
            if ($text !== null) {
                $joined[] = $text;
                $text = null;
            }
            $joined[] = $inline;
        }
        if ($text !== null) {
            $joined[] = $text;
        }

        return $this->nodeRead->withChildren($node, $joined);
    }

    /**
     * The inlines with each ruby and small caps replaced by its written content.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function lostContentInlines(array $children): array
    {
        $inlines = [];
        foreach ($children as $child) {
            $type = $this->nodeRead->kind($child);
            if ($type === NodeType::SmallCaps) {
                array_push($inlines, ...$this->contentParts($child)[0] ?? []);

                continue;
            }
            if ($type !== NodeType::Ruby) {
                $inlines[] = $child;

                continue;
            }
            $parts = $this->contentParts($child);
            $count = count($parts);
            for ($at = 0; $at + 1 < $count; $at += 2) {
                array_push($inlines, ...$parts[$at], ...[$this->nodeRead->text('(')], ...$parts[$at + 1]);
                $inlines[] = $this->nodeRead->text(')');
            }
        }

        return $inlines;
    }

    /**
     * The diagnostics of the local write inside the groups that keep their local form.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<int, array{int, int, int, int, bool}> $ranges
     * @param array<int, true> $kept
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function keptLosses(WriteResult $result, array $ranges, array $kept): array
    {
        $blocks = [];
        foreach ($ranges as [$first, $last]) {
            if (isset($kept[$first])) {
                for ($i = $first; $i <= $last; $i++) {
                    $blocks[$i] = true;
                }
            }
        }
        $diagnostics = [];
        foreach ($result->diagnostics as $diagnostic) {
            if (preg_match('~^/children/(\d+)(?:/|$)~', (string)$diagnostic->path, $m) === 1 && isset($blocks[(int)$m[1]])) {
                $diagnostics[] = $diagnostic;
            }
        }

        return $diagnostics;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<string, mixed> $options
     *
     * @return array{
     *     \MarkupCarve\Carve\Writer\ReadbackScope,
     *     \MarkupCarve\Carve\Writer\ReadbackScope
     * }
     */
    private function passesScope(array $children, array $options): array
    {
        // carve-js `prepareDocumentWriter`: each group reads with the document's definitions in scope, and a nested
        // write, as of an extension body, with the keys of its document too.
        $linkKeys = [];
        foreach (is_array($options['linkKeys'] ?? null) ? $options['linkKeys'] : [] as $key => $on) {
            if ($on === true) {
                $linkKeys[(string)$key] = true;
            }
        }
        $abbreviations = [];
        foreach ($children as $child) {
            if ($this->nodeRead->is($child, NodeType::LinkReferenceDefinition) && $this->nodeRead->string($child, 'key') !== null) {
                $linkKeys[$this->nodeRead->string($child, 'key')] = true;
            } elseif ($this->nodeRead->is($child, NodeType::AbbreviationDef) && $this->nodeRead->string($child, 'key') !== null) {
                $abbreviations[$this->nodeRead->string($child, 'key')] ??= ($this->nodeRead->string($child, 'expansion') ?? '');
            }
        }
        $foldedKeys = [];
        foreach ($linkKeys as $key => $_) {
            $foldedKeys[Chars::fold((string)$key)] = true;
        }
        $foldedTerms = [];
        foreach ($abbreviations as $key => $expansion) {
            $foldedTerms[Chars::fold((string)$key)] ??= $expansion;
        }

        return [new ReadbackScope($linkKeys, $abbreviations, false), new ReadbackScope($foldedKeys, $foldedTerms, true)];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param string|null $authored
     */
    private function passesPlanWhy(
        Node $tree,
        ?Layout $layout,
        array $options,
        array $children,
        array $nodes,
        ?string $authored,
    ): PlanWhy {
        $why = new PlanWhy(function () use ($tree, $layout, $options, $children, $nodes, $authored): ?string {
            if ($authored === null || count($nodes) !== 1 || !Counter::modeledTree($nodes[0])) {
                return null;
            }
            $plan = new Plan();
            PlanPlaces::note($plan, $children, '/children', true);
            if ($plan->undecided !== null) {
                return null;
            }
            $planned = $this->writeInternal($tree, $layout, $options + ['__plan' => $plan], null);

            return PlanReason::forGroup($plan, $children, '/children', $planned);
        });
        // A recorded check keeps the plan write among its records, so it is written there as before.
        if ($this->captured !== null) {
            $why->reason();
        }

        return $why;
    }

    /**
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>} $layoutIndex
     * @param array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>} $verbatimIndex
     * @param array<string, mixed> $options
     * @param int $rewritten
     * @param int $charged
     * @param int $writtenBytes
     * @param int $sourceBytes
     * @param int $last
     * @param int $first
     * @param \MarkupCarve\Carve\Writer\ReadbackScope $scope
     * @param \MarkupCarve\Carve\Writer\ReadbackScope $foldedScope
     * @param array<string, mixed> $parseOptions
     * @param \MarkupCarve\Carve\Writer\Check\PlanWhy $planWhy
     * @param string|null $authored
     */
    private function passesGroupState(
        ?Layout $layout,
        array $layoutIndex,
        array $verbatimIndex,
        array $options,
        int $first,
        int $last,
        int $sourceBytes,
        int $writtenBytes,
        int $charged,
        int $rewritten,
        ReadbackScope $scope,
        ReadbackScope $foldedScope,
        array $parseOptions,
        ?string $authored,
        PlanWhy $planWhy,
    ): WriterState {
        $w = new WriterState(new TreeSpell(), $this->text, $this->compare);
        $w->stageB = !$this->legacyRecovery;
        $w->shared->chars = $charged;
        $w->shared->rewritten = $rewritten;
        $w->shared->limit = max(24_000_000, max($sourceBytes, $writtenBytes) * 1000);
        $w->groupFirst = $first;
        $groupLayout = $this->remapRange($layout, $layoutIndex, $first, $last);
        $definitions = ($options['extensions'] ?? []) !== [] && ($scope->abbreviations !== [] || $scope->linkKeys !== [])
            ? $scope : null;
        $w->groupWriter = new TreeGroupWriter($options, $groupLayout, true, $this, $definitions);
        if ($this->verbatimLayout !== null) {
            $rawLayout = $this->remapRange($this->verbatimLayout, $verbatimIndex, $first, $last);
            $w->verbatimGroupWriter = new TreeGroupWriter($options, $rawLayout, true, $this, $definitions);
        }
        $w->linkKeys = $scope->linkKeys;
        $w->abbreviations = $scope->abbreviations;
        $w->foldedScope = $foldedScope;
        $w->options = $parseOptions;
        $w->authored = $authored;
        $w->planWhy = $planWhy;

        return $w;
    }

    /**
     * The memo of the group passes of one write; it keeps passes only where `plain` holds (no layout, no extensions and
     * no authored source) and there is no verbatim layout.
     *
     * @param bool $plain
     * @param \MarkupCarve\Carve\Writer\ReadbackScope $scope
     * @param array<string, mixed> $options
     */
    private function groupPassMemo(bool $plain, ReadbackScope $scope, array $options): GroupPassMemo
    {
        $plain = $plain && $this->verbatimLayout === null;
        $round = $plain && $this->coreSources === null && !$this->noteRetry && !$this->legacyRecovery
            ? $this->roundPasses?->in($scope, $options) : null;

        return new GroupPassMemo($plain, $this->coreSources !== null, $round);
    }

    /**
     * Runs the Stage B pass of a group into `w`, or replays the pass `memo` kept for the same group, and returns the
     * lines `deferredKindRescue()` gives.
     *
     * @param \MarkupCarve\Carve\Writer\Check\GroupPassMemo $memo
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array{int, string, bool} $at The index of the group's first block, its bare form and whether it
     *   is written first.
     * @param string|null $authored
     * @param array{int|null, int|null} $span
     * @param bool $recoverGroups
     *
     * @return list<string>|null
     */
    private function passGroup(
        GroupPassMemo $memo,
        WriterState &$w,
        CheckNode $document,
        array $group,
        array $at,
        ?string $authored,
        array $span,
        bool $recoverGroups,
    ): ?array {
        [$index, $bare, $lead] = $at;
        $chars = $w->shared->chars;
        $rewritten = $w->shared->rewritten;
        $key = $memo->key($group, $lead, $index, strlen($bare));
        $roundKey = $recoverGroups ? null : $memo->round?->key($group, $lead, $index, $bare);
        if ($memo->replay($key, $w, $group) || $memo->round?->replay($roundKey, $w)) {
            return null;
        }
        $this->groupPassesRun++;
        $lines = $this->runGroup($w, $document, $group, [$index, $lead], $authored, $span, $recoverGroups);
        // `keepLocalGroup()` reads the place of a group with a loss, so that group is not kept.
        if (!$recoverGroups || $w->lost === []) {
            $memo->record($key, $w, $group, $chars, $rewritten);
            $memo->round?->record($roundKey, $w, $chars, $rewritten);
        }

        return $lines;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array{int, bool} $at The index of the group's first block and whether it is written first.
     * @param string|null $authored
     * @param array{int|null, int|null} $span
     * @param bool $recoverGroups
     *
     * @return list<string>|null
     */
    private function runGroup(
        WriterState &$w,
        CheckNode $document,
        array $group,
        array $at,
        ?string $authored,
        array $span,
        bool $recoverGroups,
    ): ?array {
        [$index, $lead] = $at;
        $chars = $w->shared->chars;
        $rewritten = $w->shared->rewritten;
        $fresh = $this->noteRetry ? clone $w : $w;
        $w->passes()->writeGroup($document, $group, $lead);
        $typed = null;
        if ($recoverGroups) {
            $typed = $this->authoredLines($authored, $span);
            [$authored, $span] = (new BlankCrLines())->dropFrom($authored, $span);
            // C2-W-088: the authored spelling of a sign that no parse reports comes before the kind rescue.
            if ($w->lost !== [] && $w->rescuesSigns()) {
                $this->keepLocalGroup($w, $group, $index, $lead, $typed);
            }
        }
        // The lint round reads a written form without its CRs. The authored spelling it kept is no text of the writer
        // (C2-W-146).
        $restored = !$recoverGroups && $w->rescuesSigns() && (new BlankCrLines())->endsLine($this->authoredLines($authored, $span) ?? '');
        if ($restored) {
            $w->deferredRescue = null;
        }
        $lines = $this->deferredKindRescue($w, $group, $lead, $authored, $span);
        if ($this->noteRetry && $lines === null && $w->lost !== [] && !$w->refused() && !$w->exhausted()) {
            $spent = max($w->shared->chars - $chars, $w->shared->rewritten - $rewritten);
            if ($fresh->passes()->pendingNoteRetry($document, $group, $lead, $spent)) {
                $w = $fresh;
            } else {
                $w->passes()->spellNoteBrackets($document, $group, $lead);
            }
        }
        if ($recoverGroups && $lines !== null) {
            $w->lines = $lines;
            $w->lossLog = [];
            $w->lost = [];
        } elseif ($recoverGroups) {
            $this->keepLocalGroup($w, $group, $index, $lead, $typed);
        }
        if ($lines === null && !$restored) {
            $w->passes()->spellJoinedSigns($document, $group, $lead);
            $w->passes()->spellPendingNotes($document, $group, $lead);
        }

        return $lines;
    }
}
