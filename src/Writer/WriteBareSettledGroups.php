<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\SpanMarkRows;
use MarkupCarve\Carve\Writer\Check\TextLintEscapes;
use MarkupCarve\Carve\Writer\Check\TextRequests;

/**
 * C2-W-088: the groups of the bare form that the Stage B passes leave as they are, so the passes skip them.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteBareSettledGroups
{
    /**
     * The local writer recorded every escape and the source it wrote was the parsed source. Groups with no local
     * escape have that source as their bare form. A lone escaped div opener has its C2-W-088 colon kind decided by
     * C2-B-119 without a parse. The remaining groups, and each group with round risk, still take the ordinary Stage B pass.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $source
     * @param array<int, GroupRange> $ranges
     * @param array<string, array<int, true>> $escapes
     *
     * @return array{string, array<int, GroupRange>, array<int, true>}|null
     */
    private function certifiedLocalGroups(AstNode $tree, string $source, array $ranges, array $escapes): ?array
    {
        $byBlock = $this->escapesByBlock($escapes);
        if ($byBlock === null) {
            return null;
        }
        $children = $this->nodeRead->childList($tree);
        $settled = [];
        foreach ($ranges as [$first, $last, $start, $end]) {
            $text = substr($source, $start, $end - $start);
            $groupEscapes = [];
            for ($block = $first; $block <= $last; $block++) {
                $groupEscapes += $byBlock[$block] ?? [];
            }
            if ($this->groupHasRoundRisk($children, $first, $last)) {
                continue;
            }
            $blocks = array_slice($children, $first, $last - $first + 1, true);
            if (
                $this->localFormStands($text, $blocks, $groupEscapes) || $this->settlesOwnKinds($tree, $text, $blocks, $groupEscapes)
                || ($first === $last && $groupEscapes === [] && isset($children[$first])
                    && $this->nodeRead->kind($children[$first]) === NodeType::CodeBlock
                    && $this->nodeRead->heldLists($children[$first]) === [])
            ) {
                $settled[$first] = true;
            } elseif (
                $first === $last && isset($children[$first])
                && $this->localDivEscape($children[$first], $text, $groupEscapes, $first)
            ) {
                $settled[$first] = true;
            }
        }

        return $settled === [] ? null : [$source, $ranges, $settled];
    }

    /**
     * The escapes by the index of their top-level block; null where one stands outside the blocks.
     *
     * @param array<string, array<int, true>> $escapes
     *
     * @return array<int, array<string, array<int, true>>>|null
     */
    private function escapesByBlock(array $escapes): ?array
    {
        $byBlock = [];
        foreach ($escapes as $path => $offsets) {
            if (preg_match('~^/children/(\d+)(?:/|$)~', $path, $match) !== 1) {
                return null;
            }
            $byBlock[(int)$match[1]][$path] = $offsets;
        }

        return $byBlock;
    }

    /**
     * Whether each backslash of a group is the content of a code node or an escape that no pass removes. An open
     * attribute value before a quote or a brace in a text can take another escape (C2-W-088), and a longer run of
     * dots a shorter form, so those groups do not stand.
     *
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks By their index in the document.
     * @param array<int, array<string, array<int, true>>>|null $byBlock
     */
    private function backslashesStand(string $text, array $blocks, ?array $byBlock): bool
    {
        $count = substr_count($text, Atom::ESCAPE);
        if ($count === 0) {
            return true;
        }
        if ($byBlock === null || preg_match(self::QUOTED_VALUE, $text) === 1) {
            return false;
        }
        $escapes = [];
        foreach (array_keys($blocks) as $index) {
            $own = $byBlock[$index] ?? [];
            $escapes += $own;
            $count -= array_sum(array_map(count(...), $own));
        }

        return $count === $this->codeBackslashes($blocks) && $this->localFormStands($text, $blocks, $escapes);
    }

    /**
     * The backslashes in code, null where a text holds a brace or more than three dots in a row.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     */
    private function codeBackslashes(array $blocks): ?int
    {
        $count = 0;
        $pending = array_values($blocks);
        while (($node = array_pop($pending)) !== null) {
            if ($node instanceof ReadonlyText) {
                if (str_contains($node->value, '{') || str_contains($node->value, '....')) {
                    return null;
                }

                continue;
            }
            if ($node instanceof Code || $node instanceof CodeBlock) {
                $count += substr_count($node->value, Atom::ESCAPE);
            }
            array_push($pending, ...array_values($this->nodeRead->childList($node)));
        }

        return $count;
    }

    /**
     * Whether the pass of a group without round risk would keep the local form `text`: each caret and escaped brace
     * stands in a code span, whose content takes no escape, and `escapesStand()` holds for each text.
     *
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks By their index in the document.
     * @param array<string, array<int, true>> $escapes
     */
    private function localFormStands(string $text, array $blocks, array $escapes): bool
    {
        $left = $this->guessedMarks($text);
        if ($left === 0 && $escapes === []) {
            return true;
        }
        $pending = [[$blocks, '']];
        while (($entry = array_pop($pending)) !== null) {
            [$nodes, $parent] = $entry;
            foreach ($nodes as $index => $node) {
                $path = $parent . '/children/' . $index;
                if ($node instanceof ReadonlyText) {
                    if (!$this->escapesStand($node->value, $escapes[$path] ?? [])) {
                        return false;
                    }
                    unset($escapes[$path]);

                    continue;
                }
                if ($node instanceof Code) {
                    $left -= $this->guessedMarks($node->value);
                }
                $pending[] = [$this->nodeRead->childList($node), $path];
            }
        }

        return $left === 0 && $escapes === [];
    }

    /**
     * C2-W-088 (carve-js `leavesKindBare`): whether the escapes of a group leave no opener of their kinds bare, so its
     * pass places no more of them. Only a paragraph whose escaped lines each start with a word counts: at any other
     * place an escape can hide a block, whose bare read asks for others.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks By their index in the document.
     * @param array<string, array<int, true>> $escapes
     */
    private function settlesOwnKinds(AstNode $tree, string $text, array $blocks, array $escapes): bool
    {
        $block = $blocks[array_key_first($blocks)] ?? null;
        if (count($blocks) !== 1 || $this->nodeRead->kind($block) !== NodeType::Paragraph || $this->guessedMarks($text) > 0) {
            return false;
        }
        $prefix = strlen('/children/' . array_key_first($blocks));
        $own = [];
        foreach (explode("\n", $text) as $line) {
            if (str_contains($line, Atom::ESCAPE) && preg_match('/\A[A-Za-z]+ /', $line) !== 1) {
                return false;
            }
        }
        foreach ($escapes as $path => $offsets) {
            $own['/children/0' . substr($path, $prefix)] = $offsets;
        }

        return RepairPlanner::settlesKinds($this->nodeRead->withChildren($tree, array_values($blocks)), $own, $this->nodeRead);
    }

    /**
     * Whether the escapes only keep a quote or an ellipsis as typed. Beside any other escape the pass can place more of
     * its kind (C2-W-088).
     *
     * @param string $value
     * @param array<int, true> $escapes
     */
    private function escapesStand(string $value, array $escapes): bool
    {
        foreach ($escapes as $at => $_) {
            if (!str_contains('\'"', $value[$at]) && substr($value, $at, 3) !== '...') {
                return false;
            }
        }

        return true;
    }

    private function guessedMarks(string $text): int
    {
        return substr_count($text, Atom::CARET) + substr_count($text, '\\{');
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param int $first
     * @param int $last
     */
    private function groupHasRoundRisk(array $children, int $first, int $last): bool
    {
        for ($block = $first; $block <= $last; $block++) {
            if (isset($children[$block]) && $this->hasRoundRisk($children[$block])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Canonicalize context-independent brace groups on their own. The blank line between groups preserves their block
     * boundaries; brackets and includes can use definitions outside a group, so those take the document check, as does
     * a document with another unsettled group. More than one brace group uses Stage B together instead of starting a
     * format session for each group.
     *
     * @param array<string, DecodedValue> $options
     * @param array{string, array<int, GroupRange>, array<int, true>} $form
     */
    private function canonicalBraceGroups(array $options, array $form): ?string
    {
        [$source, $ranges, $settled] = $form;
        $joined = '';
        $at = 0;
        $found = false;
        $braceGroups = 0;
        foreach ($ranges as [$first, , $start, $end]) {
            $group = substr($source, $start, $end - $start);
            $joined .= substr($source, $at, $start - $at);
            $at = $end;
            if (isset($settled[$first])) {
                $joined .= $group;

                continue;
            }
            if (!str_contains($group, '\\{') || ++$braceGroups > 1) {
                return null;
            }
            if (strpbrk($group, Atom::OPEN . Atom::CLOSE) !== false || str_contains($group, Shape::INCLUDE_OPEN)) {
                return null;
            }
            $written = (new WriteSession())->formatWithDiagnostics($group . "\n", $options);
            if ($written->diagnostics !== [] || !str_ends_with($written->source, "\n")) {
                return null;
            }
            $joined .= substr($written->source, 0, -1);
            $found = true;
        }

        return $found ? $joined . substr($source, $at) : null;
    }

    /**
     * The format call's local write may stand in for the first group source. Only its proven groups bypass Stage B;
     * the pass writes every other group from its own bare form and the joined result is checked once.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string|null $parsed
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $escapes
     * @param array<string, array<int, true>> $pairs
     * @param bool $depthCap
     * @param bool $undecided
     * @param bool $plusEscaped
     * @param bool $hasExtensions
     *
     * @return array{string, array<int, GroupRange>, array<int, true>}|null
     */
    private function localSourceForm(
        AstNode $tree,
        ?string $parsed,
        WriteResult $result,
        array $escapes,
        array $pairs,
        bool $plusEscaped,
        bool $undecided,
        bool $depthCap,
        bool $hasExtensions,
    ): ?array {
        $ranges = $this->localRanges[1] ?? null;
        if (
            !$this->certifiesGroups || $parsed === null || $parsed !== $result->source || $result->diagnostics !== []
            || $ranges === null || count($ranges) < 2 || $this->localSpelling === null
            || $plusEscaped || $undecided || $depthCap || $pairs !== [] || $hasExtensions
            || (str_contains($parsed, Shape::LINE_COMMENT) && $this->hasFenceCommentBoundary($tree))
        ) {
            return null;
        }

        return $this->certifiedLocalGroups($tree, $parsed, $ranges, $escapes);
    }

    /**
     * A terminal fence needs its following comment while the writer chooses whether to close it (C2-W-123).
     */
    private function hasFenceCommentBoundary(AstNode $tree): bool
    {
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            $children = array_values($this->nodeRead->childList($node));
            foreach ($children as $index => $child) {
                $next = $children[$index + 1] ?? null;
                if (
                    $next !== null && $this->nodeRead->kind($next) === NodeType::Comment
                    && $this->nodeRead->form($next) !== 'block'
                    && $this->isOpenFenceHost($child) && $this->terminalFence($child)
                ) {
                    return true;
                }
                $pending[] = $child;
            }
        }

        return false;
    }

    private function isOpenFenceHost(AstNode $node): bool
    {
        return in_array($this->nodeRead->kind($node), [
            NodeType::ListNode, NodeType::ListItem, NodeType::DefinitionList,
            NodeType::DefinitionDescription, NodeType::Footnote,
        ], true);
    }

    private function terminalFence(AstNode $node): bool
    {
        while (
            in_array($this->nodeRead->kind($node), [
                NodeType::ListNode, NodeType::ListItem, NodeType::DefinitionList,
                NodeType::DefinitionDescription, NodeType::Footnote, NodeType::BlockQuote,
                NodeType::Div, NodeType::Admonition, NodeType::Directive,
                NodeType::FigureGroup, NodeType::LineBlock,
            ], true)
        ) {
            $children = $this->nodeRead->childList($node);
            $last = end($children);
            if (!$last instanceof AstNode) {
                return false;
            }
            $node = $last;
        }

        return (in_array($this->nodeRead->kind($node), [NodeType::CodeBlock, NodeType::RawBlock], true) && !(new RawFence())->isText($node))
            || ($this->nodeRead->kind($node) === NodeType::Comment && $this->nodeRead->form($node) === 'block');
    }

    /**
     * One text node and one escaped colon at its first byte are the entire source of a paragraph div opener.
     *
     * @param \MarkupCarve\Carve\Ast\Node $block
     * @param string $source
     * @param array<string, array<int, true>> $escapes
     * @param int $index
     */
    private function localDivEscape(AstNode $block, string $source, array $escapes, int $index): bool
    {
        if ($this->nodeRead->kind($block) !== NodeType::Paragraph) {
            return false;
        }
        $inlines = $this->nodeRead->childList($block);
        if (count($inlines) !== 1 || $this->nodeRead->kind($inlines[0]) !== NodeType::Text) {
            return false;
        }
        $bare = $this->nodeRead->value($inlines[0]);

        return $source === Atom::ESCAPE . $bare && $escapes === ['/children/' . $index . '/children/0' => [0 => true]]
            && LineShapes::div($bare, 0, strlen($bare)) !== null;
    }

    /**
     * The mirror of `tree` the passes compare with, its tables marked as carve-js `addSpanMarks` marks them (C2-W-145).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    private function passesMirror(AstNode $tree): Node
    {
        $positions = $this->parsedSource === null;
        $marks = new SpanMarkRows($this->nodeRead, $tree);

        $input = new ReadonlyInput(kinds: true, positions: $positions, nodeIds: false);

        return Node::mirrorReadonly($tree, new ReadbackPrint($input, written: true, marks: $marks->rows === [] ? null : $marks));
    }

    /**
     * The local write's source and groups where the passes may read it back: it wrote `source` and the compare trimmed
     * nothing from the tree.
     *
     * @param array{string, array<int, GroupRange>|null}|null $localRanges
     * @param string $source
     * @param array<string, array<int>> $removed
     * @param bool $spelled Whether the local write recorded every backslash it wrote (`TextWriteContext::spelling()`).
     *
     * @return array{string, array<int, GroupRange>, bool}|null
     */
    private function localForm(?array $localRanges, string $source, array $removed, bool $spelled): ?array
    {
        if ($localRanges === null || $removed !== [] || $localRanges[0] !== $source || $localRanges[1] === null) {
            return null;
        }

        return [$localRanges[0], $localRanges[1], $spelled];
    }

    /**
     * The form the passes start from, its group ranges, the groups that keep their range in it and whether the local
     * write stands in for the bare form; null where the bare write is needed. A given `form` is used as it is. The local
     * write stands in where the write has no layout and no extensions (`plain`) and it recorded every backslash it
     * wrote: a group it spells without a backslash is spelled so bare too, and the gaps between groups take no escape.
     * Its groups with a backslash go to the passes, which write them bare themselves.
     *
     * @param array{string, array<int, GroupRange>|null, array<int, true>|null}|null $form
     * @param array{string, array<int, GroupRange>, bool}|null $localForm
     * @param bool $plain
     *
     * @return array{string, array<int, GroupRange>|null, array<int, true>|null, bool}|null
     */
    private function passesStart(?array $form, ?array $localForm, bool $plain): ?array
    {
        if ($form !== null) {
            return [...$form, false];
        }
        if ($localForm === null || !$localForm[2] || !$plain || $this->inGroups) {
            return null;
        }
        // The bare write would place no backslash of C2-W-125 itself, which only an unrecorded local one stands for.
        $this->bareRepaired = false;

        return [$localForm[0], $localForm[1], null, true];
    }

    /**
     * The groups a pass would keep in their bare form, by the index of their first block. A pass writes its group bare
     * and keeps that form where it reads back as the group and the lint step (C2-W-146) asks for no pair or caret escape.
     * A group settles so where its blocks are `plain()`, its text takes no pair escape and holds no caret, and one
     * read-back of a whole form gives, inside the group's own bytes, blocks that print as the group's (the first equality
     * of a pass's `writerEqual`). That form is the local write where it writes the group as the bare form does: its
     * escapes elsewhere keep a neighbor that misreads bare from taking the group in, as for a pass that reads it alone.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param bool $plainWrite Whether the write has no layout and no extensions, whose groups the passes scope themselves.
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Node\Document $read The read-back of a whole form.
     * @param array{string, array<int, GroupRange>|null, bool} $bareForm The bare form, its groups and whether the local
     *   write stands in for it (`passesBare()`), where only a group without a backslash is known to be spelled bare.
     * @param array{string, array<int, GroupRange>, bool}|null $localForm The local write and its groups, read back in place of
     *   the bare form where known.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes The blocks of the passes' mirror of the tree.
     *
     * @return array<int, true>
     */
    private function bareSettledGroups(
        AstNode $tree,
        bool $plainWrite,
        Closure $read,
        array $bareForm,
        ?array $localForm,
        array $nodes,
    ): array {
        [$bare, $ranges, $standIn] = $bareForm;
        $children = $this->nodeRead->childList($tree);
        if (!$this->certifiesGroups || $ranges === null || !$plainWrite || $this->inGroups || !array_is_list($children)) {
            return [];
        }
        $paired = [];
        foreach (array_keys(Text::treePairOpeners($tree, [])) as $path) {
            $paired[(int)explode('/', (string)$path)[2]] = true;
        }
        [$source, $readRanges] = $localForm ?? [$bare, $ranges];
        $readAt = [];
        foreach ($readRanges as $range) {
            $readAt[$range[0]] = $range;
        }
        $candidates = [];
        foreach ($ranges as $range) {
            $form = substr($bare, $range[2], $range[3] - $range[2]);
            $within = $readAt[$range[0]] ?? null;
            if (
                $within !== null && $within[1] === $range[1]
                && substr($source, $within[2], $within[3] - $within[2]) === $form
                && (!$standIn || !str_contains($form, Atom::ESCAPE))
                && $this->settlesBare($children, $range, $form, $paired)
            ) {
                $candidates[] = $within;
            }
        }
        if ($candidates === []) {
            return [];
        }
        $readBlocks = $this->nodeRead->childList($read($source));
        $spans = $this->readBlockSpans($readBlocks);
        if ($spans === null) {
            return [];
        }
        $prints = $this->compare->prints();
        $settled = [];
        $from = 0;
        foreach ($candidates as [$first, $last, $start, $end]) {
            $at = $this->readBlocksWithin($spans, $start, $end, $last - $first + 1, $from);
            if ($at === null) {
                continue;
            }
            for ($i = $first; $i <= $last; $i++) {
                $block = $readBlocks[$at + $i - $first];
                if (!isset($nodes[$i]) || $nodes[$i]->print() !== $prints->printNode($block)) {
                    continue 2;
                }
            }
            $settled[$first] = true;
        }

        return $settled;
    }

    /**
     * Whether the blocks of `range` can keep their bare text `form`: each is `plain()` and outside `paired`, and the text
     * holds no caret the lint step could escape.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array{int, int, int, int, bool} $range
     * @param string $form
     * @param array<int, true> $paired The blocks whose text takes a pair escape (C2-W-146).
     */
    private function settlesBare(array $children, array $range, string $form, array $paired): bool
    {
        $lint = new TextLintEscapes();
        if (str_contains($form, '^') || $lint->pairContext($form)) {
            return false;
        }
        // The marks in the source can be the syntax of a node, as the braces of its attributes, which asks for nothing.
        if ($lint->possible($form) && $this->textAsks(array_slice($children, $range[0], $range[1] - $range[0] + 1))) {
            return false;
        }
        for ($i = $range[0]; $i <= $range[1]; $i++) {
            if (
                isset($paired[$i]) || !isset($children[$i]) || !$this->settlesPlain($children[$i])
                || $this->hasRoundRisk($children[$i])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a text of the blocks may ask for a lint escape (C2-W-146).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     */
    private function textAsks(array $blocks): bool
    {
        return (new TextRequests($this->nodeRead))->blocks($this->nodeRead->document($blocks), null) !== [];
    }

    /**
     * `plain()`, or a heading with an id whose content is: the id is written, so the heading reads alone as in the
     * whole form, and it feeds the resolve stage there as the pass's document scope does.
     */
    private function settlesPlain(AstNode $node): bool
    {
        if (!$node instanceof Heading || !$this->nodeRead->hasId($node)) {
            return $this->plain($node);
        }
        foreach ($node->children as $child) {
            if (!$child instanceof AstNode || !$this->plain($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The byte span of each read-back block, in order; null where a block has no position.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     *
     * @return list<array{int, int}>|null
     */
    private function readBlockSpans(array $blocks): ?array
    {
        $spans = [];
        foreach ($blocks as $block) {
            $pos = property_exists($block, 'pos') ? $block->pos : null;
            if (!$pos instanceof Position) {
                return null;
            }
            $spans[] = [$pos->startOffset, $pos->endOffset];
        }

        return $spans;
    }

    /**
     * The index of the first of `count` read-back blocks that lie inside the bytes `start` to `end` and are the only
     * ones there, or null where a block crosses either edge or the count differs.
     *
     * @param list<array{int, int}> $spans
     * @param int $count
     * @param int $end
     * @param int $start
     * @param int $skip The first span that can end after `start`; a later call with a later `start` resumes there.
     */
    private function readBlocksWithin(array $spans, int $start, int $end, int $count, int &$skip = 0): ?int
    {
        $at = null;
        for ($index = $skip, $n = count($spans); $index < $n; $index++) {
            [$from, $to] = $spans[$index];
            if ($to <= $start) {
                $skip = $index + 1;

                continue;
            }
            if ($from < $start) {
                return null;
            }
            $at = $index;

            break;
        }
        if ($at === null || !isset($spans[$at + $count - 1]) || $spans[$at + $count - 1][1] > $end) {
            return null;
        }
        $next = $spans[$at + $count] ?? null;

        return $next === null || $next[0] >= $end ? $at : null;
    }

    /**
     * C2-W-088: the form of a group that ends in the last fallback of the procedure, its authored spelling, null where it
     * has a loss.
     *
     * @param string $text The authored group.
     * @param array<string, DecodedValue> $options
     */
    private function formattedAlone(string $text, array $options): ?string
    {
        $written = Writer::formatWithDiagnostics($text, $options);

        return $written->diagnostics === [] ? rtrim($written->source, "\n") : null;
    }
}
