<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @internal
 */
trait BlocksRules1
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_BLOCK_BLOCK_EXTENSION = [NodeType::CodeBlock, NodeType::BlockExtension];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LIST_DEFINITION_LIST = [NodeType::ListNode, NodeType::DefinitionList];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LIST_FOOTNOTE_DEFINITION_LIST = [NodeType::ListNode, NodeType::Footnote, NodeType::DefinitionList];

    public function __construct(private State $w)
    {
        $this->inline = new Inline($w);
    }

    private function tables(): TableWriter
    {
        return $this->tables ??= new TableWriter($this->w, $this->inline);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path Path of the list.
     * @param string $prefix
     * @param bool $tight
     * @param string|null $tailPrefix The content column after a marker-line first block.
     *
     * @return void
     */
    public function blocks(array $nodes, string $path, string $prefix, bool $tight = false, ?string $tailPrefix = null): void
    {
        $this->blockDepth++;
        if ($path === '/children') {
            $this->planIndents($nodes, $path);
        }
        try {
            $this->siblings($nodes, $path, $prefix, $tight ? self::TIGHT_ITEM : self::BLOCKS, $tailPrefix);
        } finally {
            $this->blockDepth--;
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param string $prefix
     * @param int $layout
     * @param string|null $tailPrefix
     *
     * @return void
     */
    private function siblings(array $nodes, string $path, string $prefix, int $layout, ?string $tailPrefix = null): void
    {
        $read = $this->w->read;
        $before = null;
        // The last block that is no comment: comments do not keep two lists apart (C2-B-053).
        $list = null;
        $count = count($nodes);
        $followingAt = 0;
        $reach = [null, 0];
        for ($at = 0; $at < $count; $at++) {
            $prefix = $this->laterBodyPrefix($before, $prefix, $tailPrefix);
            $node = $nodes[$at];
            $rootGroup = $path === '/children';
            $first = $at;
            $undecided = false;
            if ($rootGroup) {
                $this->w->beginRepairGroup($node);
                $undecided = $this->w->text->enterGroup();
            }
            $start = count($this->w->lines);
            $lead = $this->w->lead;
            $leadSkip = $this->w->leadSkip;
            $bareDotLead = $this->w->bareDotLead;
            $afterDescriptions = $this->w->afterDescriptions;
            $prewritten = $this->w->prewritten;
            $openFences = $this->w->openFences;
            $starts = count($this->w->starts);
            $losses = count($this->w->losses);
            try {
                $followingAt = $this->followingAfter($nodes, $at, $followingAt);
                $reach = $this->reachTo($nodes, $at, $reach);
                $this->reaching = $this->nodeAt($nodes, $reach[0]);
                $this->beforeSibling($nodes, $at, $followingAt, $before, $list, $path, $prefix, $layout);
                $next = $nodes[$at + 1] ?? null;
                $this->markFenceBeforeComment($node, $path . '/' . $at, $next instanceof Node ? $next : null);
                $written = count($this->w->lines);
                $this->w->afterDescriptions = $before instanceof DefinitionList;
                if ($read->isAny($node, self::KINDS_CODE_BLOCK_BLOCK_EXTENSION) && $this->hasCaption($node)) {
                    $at = $this->captionedCode($nodes, $at, $path, $prefix);
                } else {
                    $this->sibling($node, $path, $at, $prefix);
                }
            } catch (RepairRefused $e) {
                if (!$rootGroup) {
                    throw $e;
                }
                array_splice($this->w->lines, $start);
                array_splice($this->w->starts, $starts);
                array_splice($this->w->losses, $losses);
                $this->w->lead = $lead;
                $this->w->leadSkip = $leadSkip;
                $this->w->bareDotLead = $bareDotLead;
                $this->w->afterDescriptions = $afterDescriptions;
                $this->w->prewritten = $prewritten;
                $this->w->openFences = $openFences;
                $this->w->refuseRepair($path . '/' . $at);
                $this->w->endRepairGroup();
                $this->w->text->leaveGroup($undecided);

                continue;
            }
            if ($rootGroup) {
                // C2-W-122: an outdented attribute can precede intervening comments.
                // Keep its entire run with the list it decorates.
                $attributesFor = $prewritten ?? $this->w->prewritten;
                $joins = $attributesFor !== null
                    || $this->joinsGroup($before, $node, $path . '/' . $first);
                $this->endRootGroup($first, $at, $written, $undecided, $joins);
            }
            if (count($this->w->lines) === $written) {
                // C2-W-029: a block that writes nothing leaves no blank line behind.
                array_splice($this->w->lines, $start);

                continue;
            }
            $before = $node;
            if (!$node instanceof Comment) {
                $list = $node;
            }
        }
    }

    /**
     * The marker-line lead shifts the first block, while later siblings use the item's content column.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $before
     * @param string $prefix
     * @param string|null $tailPrefix
     */
    private function laterBodyPrefix(?Node $before, string $prefix, ?string $tailPrefix): string
    {
        return $before !== null && $tailPrefix !== null ? $tailPrefix : $prefix;
    }

    /**
     * Records a top-level block group that wrote lines, for the group check of `Writer`.
     *
     * @param int $first
     * @param int $last
     * @param int $written The first line of the group.
     * @param bool $outer The undecided record of the groups before it.
     * @param bool $joins Whether the block joins the group of the block before it.
     *
     * @return void
     */
    private function endRootGroup(int $first, int $last, int $written, bool $outer, bool $joins): void
    {
        $this->w->endRepairGroup();
        $undecided = $this->w->text->leaveGroup($outer);
        if (!$this->w->recordGroups || count($this->w->lines) === $written) {
            return;
        }
        $previous = array_key_last($this->w->rootGroups);
        if ($joins && $previous !== null && $this->w->rootGroups[$previous][1] === $first - 1) {
            [$from, , $start, , $before] = $this->w->rootGroups[$previous];
            $this->w->rootGroups[$previous] = [$from, $last, $start, count($this->w->lines), $before || $undecided];

            return;
        }
        $this->w->rootGroups[] = [$first, $last, $written, count($this->w->lines), $undecided];
    }

    /**
     * C2-B-016: a description mark reads differently below a description list, also behind a blank line, so a
     * paragraph there is repaired in one group with the list. C2-W-154 also needs the preceding container
     * during repair, or a typed lead is indented as if it opened the document. Include every dependency
     * of the C2-W-155 indent plan, even when an attribute must stay outdented to end the preceding body.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $before
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     */
    private function joinsGroup(?Node $before, Node $node, string $path): bool
    {
        // C2-W-123 needs the sibling comment on every rewrite of the container.
        if ($before !== null && $this->needsOpenFence($before, $node)) {
            return true;
        }
        if (isset($this->indentPlan[$path]) && $before !== null && $this->isOpenContainer($before)) {
            return true;
        }

        return $node instanceof Paragraph && ($before instanceof DefinitionList
            || ($before !== null && $this->isOpenContainer($before) && $this->opensWithTypedLead($node)));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param int $at
     * @param string $prefix
     *
     * @return void
     */
    private function sibling(Node $node, string $path, int $at, string $prefix): void
    {
        $this->block($node, $path . '/' . $at, isset($this->indentPlan[$path . '/' . $at]) ? $prefix . ' ' : $prefix);
    }

    /**
     * C2-W-155: plans which top-level blocks are written one space in. Below a list, description list or footnote
     * the indented block would belong to it after the blank line (C2-B-025, C2-B-026), so the writer takes, in this
     * order: the block's attribute line at column 0 (C2-B-097, C2-B-091), else the list or description list above
     * indented too with the same test repeated upward, else no spelling (C2-W-117, reported at the paragraph).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return void
     */
    private function planIndents(array $nodes, string $path): void
    {
        $this->indentPlan = [];
        $this->spelledLeads = [];
        $count = count($nodes);
        $above = $this->blocksAbove($nodes);
        for ($next = 1; $next < $count; $next++) {
            $at = $above[$next];
            $node = $at === null ? null : $nodes[$at];
            $paragraph = $nodes[$next];
            if (
                $at === null
                || !$this->indentedAbove($node, $paragraph, $path . '/' . $next, $path . '/' . $at)
            ) {
                continue;
            }
            $marks = $this->indentChain($nodes, $above, $at, $path);
            if ($marks === []) {
                continue;
            }
            foreach ($marks as $index => $outdented) {
                $this->indentPlan[$path . '/' . $index] = $outdented;
            }
            $this->spelledLeads[$path . '/' . $next] = true;
        }
    }

    /**
     * C2-W-155: walks upward from the list or description list at `at` and returns the blocks to write one space in,
     * true where the attribute line stays at column 0, or none where no spelling keeps the tree. The order of the
     * repairs lives here (carve#6418).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, int|null> $above
     * @param int $at
     * @param string $path
     *
     * @return array<int, bool>
     */
    private function indentChain(array $nodes, array $above, int $at, string $path): array
    {
        $marks = [];
        $current = $at;
        while (true) {
            $aboveAt = $above[$current];
            $container = $aboveAt === null ? null : $nodes[$aboveAt];
            $node = $nodes[$current];
            if ($container === null || !$this->isOpenContainer($container)) {
                return $marks + [$current => false];
            }
            if ($this->ownAttributes($node, $path . '/' . $current) !== '') {
                return $marks + [$current => true];
            }
            if (!$this->w->read->isAny($container, self::KINDS_LIST_DEFINITION_LIST)) {
                return [];
            }
            $marks[$current] = false;
            $current = $aboveAt;
        }
    }

    /**
     * For each block, the index of the last block above it that is no comment-only line, or null where no container
     * reaches it. Comment-only lines are not seen by block structure (C2-B-137); a comment block, a region marker line
     * and the comment line of C2-W-123 close the containers above (C2-B-053, C2-W-155).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, int|null>
     */
    private function blocksAbove(array $nodes): array
    {
        $above = [];
        $reach = [null, 0];
        $count = count($nodes);
        for ($index = 0; $index < $count; $index++) {
            $reach = $this->reachTo($nodes, $index, $reach);
            $above[$index] = $reach[0];
        }

        return $above;
    }

    /**
     * Moves the walk of `blocksAbove` on to the block at `at`: the block reaching it and the next index to read.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param array{0: int|null, 1: int} $reach
     *
     * @return array{0: int|null, 1: int}
     */
    private function reachTo(array $nodes, int $at, array $reach): array
    {
        [$last, $index] = $reach;
        for (; $index < $at; $index++) {
            $node = $nodes[$index] ?? null;
            if (!$node instanceof Node) {
                continue;
            }
            if (!$this->isCommentLine($node)) {
                $last = $index;

                continue;
            }
            $previous = $nodes[$index - 1] ?? null;
            $fenceEnds = $last === $index - 1 && $previous !== null && $this->isOpenContainer($previous)
                && $this->lastFence($previous) !== null;
            if ($fenceEnds || $this->isRegionMarker($node)) {
                $last = null;
            }
        }

        return [$last, $index];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int|null $at
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function nodeAt(array $nodes, ?int $at): ?Node
    {
        $node = $at === null ? null : ($nodes[$at] ?? null);

        return $node instanceof Node ? $node : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    private function isRegionMarker(Node $node): bool
    {
        $marker = '/^[ \t]*#(?:region[ \t]+[A-Za-z_][A-Za-z0-9_-]*|endregion(?:[ \t]+[A-Za-z_][A-Za-z0-9_-]*)?)$/';

        return preg_match($marker, $this->w->read->value($node)) === 1;
    }

    /**
     * The attribute line the writer puts above the list or description list `node`, or ''.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function ownAttributes(Node $node, string $path): string
    {
        return $node instanceof ListNode
            ? $this->listAttributes($node, $this->lists()->markers($node, $path)[1])
            : BraceBlock::of($node);
    }

    /**
     * The prefix of the attribute line of the block at `path`: column 0 where C2-W-155 keeps it there.
     *
     * @param string $path
     * @param string $prefix
     *
     * @return string
     */
    private function attributePrefix(string $path, string $prefix): string
    {
        return ($this->indentPlan[$path] ?? false) ? substr($prefix, 0, -1) : $prefix;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param int $followingAt
     * @param \MarkupCarve\Carve\Ast\Node|null $before
     * @param \MarkupCarve\Carve\Ast\Node|null $list
     * @param string $path
     * @param string $prefix
     * @param int $layout
     *
     * @return void
     */
    private function beforeSibling(
        array $nodes,
        int $at,
        int $followingAt,
        ?Node $before,
        ?Node $list,
        string $path,
        string $prefix,
        int $layout,
    ): void {
        $this->belowSibling = $path === '/children' ? $before : null;
        $this->above = $path !== '/children' ? null : ($this->isCommentLine($before) ? $this->reaching : $before);
        $node = $nodes[$at];
        $following = $nodes[$followingAt] ?? null;
        $followingPath = $path . '/' . $followingAt;
        $attributes = '';
        if (
            $this->isCommentLine($node) && $before !== null && $this->isOpenContainer($before) && $following !== null
            && $this->w->prewritten !== $followingPath
        ) {
            $attributes = $this->followingAttributes($following, $followingPath);
        }
        if ($this->isCommentLine($node) && $this->w->prewritten === $followingPath) {
            // The attribute line written above the comments closes the container (C2-W-122).
            $this->reaching = null;
        }
        if ($before !== null) {
            $nested = $layout === self::ENTRIES || ($layout === self::TIGHT_ITEM && $this->isNestedList($before, $node, $at, $path));
            $blanks = $attributes !== '' ? 1 : ($this->w->prewritten === $path . '/' . $at ? 0
                : $this->blankLinesBetween($before, $list, $node, $nested, $path . '/' . $at));
            // A document that starts with an empty block needs its own
            // leading line before the separator to the next sibling.
            if ($blanks > 0 && $path === '/children' && count($this->w->lines) === 1 && $this->w->lines[0] === '') {
                $blanks++;
            }
            for (; $blanks > 0; $blanks--) {
                $this->w->emit($prefix, '');
            }
        }
        if ($attributes !== '') {
            $this->w->emit($prefix, $attributes);
            $this->w->prewritten = $followingPath;
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param int $previous
     *
     * @return int
     */
    private function followingAfter(array $nodes, int $at, int $previous): int
    {
        return $previous > $at ? $previous : $this->afterComments($nodes, $at);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     *
     * @return int
     */
    private function afterComments(array $nodes, int $at): int
    {
        $next = $at + 1;
        while (isset($nodes[$next]) && $this->isCommentLine($nodes[$next])) {
            $next++;
        }

        return $next;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     *
     * @return bool
     */
    private function isCommentLine(?Node $node): bool
    {
        $read = $this->w->read;

        return $node !== null && $node instanceof Comment && ($read->form($node) ?? '') !== 'block';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node|null $list
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $nested
     * @param string $path
     *
     * @return int
     */
    private function blankLinesBetween(Node $before, ?Node $list, Node $node, bool $nested, string $path): int
    {
        $read = $this->w->read;
        if ($node instanceof Comment) {
            return $this->blankLinesBeforeComment($before, $node, $path);
        }
        if ($list !== null && $this->lists()->sameKind($list, $node)) {
            return 3;
        }
        if ($list !== null && $node instanceof ListNode && $this->adjacentOrdered($list, $node)) {
            // The next list's attribute line would be a lazy line of the open paragraph above it (C2-B-024).
            return $this->takesLineBelow($list)
                && $this->listAttributes($node, $this->lists()->markers($node, $path)[1]) !== '' ? 1 : 0;
        }

        if ($this->directBelowContainer($before, $node, $path)) {
            return 0;
        }

        return $nested ? 0 : 1;
    }

    /**
     * C2-W-154: a top-level paragraph that would open with a typed opener, below a list, footnote or description
     * whose last block takes no lazy line, is written on the line directly after it; the opener closes it and stays
     * text (C2-B-026).
     *
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return bool
     */
    private function directBelowContainer(Node $before, Node $node, string $path): bool
    {
        $read = $this->w->read;

        return $read->isAny($before, self::KINDS_LIST_FOOTNOTE_DEFINITION_LIST)
            && $node instanceof Paragraph
            && preg_match('#^/children/\d+$#', $path) === 1 && BraceBlock::of($node) === ''
            && $this->listEnd($before) === 'closed' && $this->opensWithTypedLead($node);
    }

    /**
     * C2-W-155: a top-level paragraph that would open with a typed opener, below a list or description list whose last
     * block takes a lazy line, follows that list written one space in, so its indented first line stays outside it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $beforePath
     *
     * @return bool
     */
    private function indentedAbove(Node $before, Node $node, string $path, string $beforePath): bool
    {
        $read = $this->w->read;

        return $read->isAny($before, self::KINDS_LIST_DEFINITION_LIST)
            && $node instanceof Paragraph
            && preg_match('#^/children/\d+$#', $path) === 1 && BraceBlock::of($node) === ''
            && $this->listEnd($before, $beforePath) === 'lazy' && $this->opensWithTypedLead($node);
    }

    /**
     * How the block a list, footnote or description ends on treats a column-0 line directly below it: `lazy` where
     * the line would continue it (C2-B-024) or a blank line before its final comment lines still separates it
     * (C2-B-137, C2-W-005), `closed` where the line closes it (C2-B-026), or `unknown` for a fallback or empty container.
     * A caption takes no unindented line (C2-B-234).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string|null $path
     *
     * @return string
     */
    private function listEnd(Node $node, ?string $path = null): string
    {
        $read = $this->w->read;
        $type = $read->kind($node);
        if ($type === NodeType::BlockExtension && $read->sourceBody($node) === null) {
            $fallback = $read->nodes($node, 'fallback') ?? [];
            $last = array_key_last($fallback);

            return $last === null ? 'unknown' : $this->listEnd($fallback[$last], $path === null ? null : $path . '/fallback/' . $last);
        }
        if ($type === NodeType::BlockQuote && $this->fencedQuote($node, $path)) {
            return 'closed';
        }
        if ($type !== null && ($type === NodeType::BlockQuote || in_array($type, Position::OPEN_CONTAINER_KINDS, true))) {
            $children = array_values($read->childList($node));
            if ($children === []) {
                return $type === NodeType::BlockQuote ? 'closed' : 'unknown';
            }

            return $this->containerEnd($type, $children, $path);
        }
        if (
            $type === NodeType::Paragraph || (new RawFence())->isText($node)
            || ($type === NodeType::Comment && $read->form($node) === 'line')
        ) {
            return 'lazy';
        }

        return $type !== null && (isset(self::LEAF_KINDS[$type->value]) || in_array($type, self::KINDS_BLOCK_QUOTE_DIV_AND_4, true))
            ? 'closed' : 'unknown';
    }

    /**
     * Planning sees the layout path before the writer records the emitted quote form.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string|null $path
     */
    private function fencedQuote(Node $node, ?string $path): bool
    {
        return $path === null ? ($this->fencedQuotes[spl_object_id($node)] ?? false) : $this->w->entry($path)?->fenced === true;
    }

    /**
     * `listEnd()` of a container with these children: the last block that is no comment line decides, unless a blank
     * line stands before or among the comment lines after it.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string|null $path
     *
     * @return string
     */
    private function containerEnd(NodeType $type, array $children, ?string $path): string
    {
        $last = count($children) - 1;
        while ($last >= 0 && $this->isCommentLine($children[$last])) {
            $last--;
        }
        if ($last < 0) {
            return $type === NodeType::ListNode ? 'lazy' : 'closed';
        }
        $count = count($children);
        for ($next = $last + 1; $next < $count; $next++) {
            $before = $children[$next - 1];
            $comment = $children[$next];
            $beforePath = $path === null ? null : $path . '/children/' . ($next - 1);
            if ($this->commentBlankLines($before, $comment, beforePath: $beforePath) > 0) {
                return 'lazy';
            }
        }

        return $this->listEnd($children[$last], $path === null ? null : $path . '/children/' . $last);
    }
}
