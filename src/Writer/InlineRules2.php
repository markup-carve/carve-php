<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @internal
 */
trait InlineRules2
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE = [
        NodeType::Code,
        NodeType::Math,
        NodeType::LiteralInline,
        NodeType::RawInline,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK = [NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param mixed $following
     * @param string $part
     * @param string $path
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param bool $traced
     */
    private function markFollowingPairedEscape(
        AstNode $node,
        mixed $following,
        string $part,
        string $path,
        int $at,
        Context $c,
        bool $traced,
    ): void {
        $closer = self::PAIRED[$this->read->kind($node)->value ?? ''] ?? '';
        if (
            !$traced && $following instanceof AstNode && $following instanceof ReadonlyText
            && str_starts_with($this->read->value($following), $closer) && str_contains($part, '\\{' . $closer)
            && $this->holdsBracedOpener($node, $closer)
            && self::keepsTextBehind($this->read->value($following), $closer, $c)
        ) {
            $c->runPairEscapes[$path . '/' . ($at + 1)][0] = true;
        }
    }

    /**
     * In the bare spelling the node's own opener is left open and takes the first `$mark}` behind it. carve-js keeps the
     * trial only where the text keeps characters past that closer; with no closer in the text, only where the mark could
     * open (a character behind it that is no space and no run of the mark), outside brackets and outside spans of
     * other marks.
     */
    private static function keepsTextBehind(string $value, string $mark, Context $c): bool
    {
        $at = strpos($value, $mark . '}');
        if ($at === false) {
            $second = $value[1] ?? ' ';

            return $second !== $mark && !ctype_space($second) && !$c->inBracket
                && ($c->marks === '' || str_contains($c->marks, $mark));
        }

        return $at + 2 < strlen($value);
    }

    /**
     * Whether the content of `$node` spells a braced opener of its own mark. An escaped `{` before the closer of the
     * node, as in `{/a{\{/}`, is none, and carve-js places no trial behind it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     */
    private function holdsBracedOpener(AstNode $node, string $mark): bool
    {
        foreach ($this->read->childList($node) as $child) {
            if (str_contains(self::openText($child, $mark), '{' . $mark)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $part The source written for the node.
     * @param bool $text
     * @param int $hyphens
     * @param int $dots
     * @param bool $dotted
     * @param bool $traced
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $visible
     * @param \MarkupCarve\Carve\Ast\Node|null $visibleNode
     *
     * @return int
     */
    private function contentAfterNode(
        AstNode $node,
        string $part,
        bool $text,
        int $hyphens,
        int &$dots,
        bool $dotted,
        bool $traced,
        Context $c,
        int &$visible,
        ?AstNode &$visibleNode,
    ): int {
        if ($text) {
            $spelled = $this->read->value($node);
            $length = strlen($spelled);
        }
        if (!$traced) {
            // The hyphens the node ends a run with: a text's, with those before it when it is all hyphens, and one
            // for a dash node (C2-W-125 case four).
            if ($text) {
                $run = $length - strlen(rtrim($spelled, '-'));
                $hyphens = $run === $length ? $hyphens + $run : $run;
            } else {
                $hyphens = $c->last === 0x2D ? 1 : 0;
            }
            $dots = $dotted ? $this->dotsAfter($node, $dots) : 0;
        }
        if ($text) {
            $c->escapeFollowingPipeAt = $c->escapeFollowingPipeAt >= $length
                ? $c->escapeFollowingPipeAt - $length : -1;
        }
        if (!$node instanceof Comment || $this->read->string($node, 'form') !== Position::COMMENT_FORM) {
            if ($node === $this->replaced) {
                [$visible, $visibleNode] = $this->lastVisible ?? [$visible, $visibleNode];
            } elseif ($part !== '') {
                $visible = $c->lineStart ? -1 : $c->last;
                $visibleNode = $node;
            }
            if (!$text || $length > 0) {
                $this->lastVisible = [$visible, $visibleNode];
            }
        } else {
            $visible = $this->visibleBehindComment($node, $visible);
        }

        return $hyphens;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $dots
     * @param int $hyphens
     * @param bool $traced
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param bool $text
     * @param mixed $following
     * @param int $next
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $path
     * @param int $at
     * @param array<int, int> $dotsAhead
     * @param int $visible
     * @param \MarkupCarve\Carve\Ast\Node|null $visibleNode
     * @param string $out
     */
    private function prepareContentNode(
        array $nodes,
        AstNode $node,
        int $at,
        string $path,
        Context $c,
        int $next,
        ?NodeType $type,
        bool $text,
        mixed $following,
        bool $traced,
        int $hyphens,
        int $dots,
        array $dotsAhead,
        int $visible,
        ?AstNode $visibleNode,
        string &$out,
    ): ?int {
        if (!$traced) {
            // Neighbor fields stay on Context because every inline node reads them.
            // C2-W-099, C2-I-114: the hyphen and dot runs a text continues.
            $c->hyphensBefore = $text ? $hyphens : 0;
            $c->hyphenAfter = $text && $following instanceof ReadonlyText && str_starts_with($following->value, Atom::HYPHEN);
            $c->lastInContent = $text && $following === null;
            $c->dotsBefore = $text ? $dots : 0;
            $c->dotsAfter = $text ? $dotsAhead[$at + 1] ?? 0 : 0;
            if ($node instanceof ReadonlyText && $node->value === '') {
                $this->loseLoneEmptyText($nodes, $at, $path);
            }
        }
        $typeName = $type->value ?? '';
        if (!$text && !isset(self::VERBATIM[$typeName])) {
            $c->escapeFollowingPipeAt = -1;
        }
        $c->lineCommentBefore = $text && $at > 1 && $this->followsLineComment($nodes, $at);
        $c->afterText = Kinds::of($visibleNode) === NodeType::Text;
        $this->before = $visibleNode;
        $this->visibleLast = $visible;
        $this->commentBefore = $this->isBracedComment($nodes[$at - 1] ?? null);
        $this->commentBehind = $this->isBracedComment($following);
        // The first character behind the node, which `listed()` reads too; past a braced comment it is searched.
        $firstFollowing = $this->firstBehind($nodes, $at, $c, $next);
        $this->visibleNext = $firstFollowing !== null && !$this->commentBehind && !$node instanceof Comment
            ? $firstFollowing : $this->characterBehind($nodes, $at, $c, $next);
        $this->textNext = $this->textFollows($nodes, $at);
        $this->quoteNext = $type === NodeType::SmartPunctuation ? $this->quoteNeighbor($nodes, $at) : -1;
        $c->lineTail = null;
        $c->lineAfterSpan = '';
        $c->lineAfterSpanEnds = false;
        $c->lineAfterSpanPipeSource = -1;
        $c->lineAfterSpanPipeText = -1;
        if (isset(self::VERBATIM[$typeName])) {
            $this->setFollowingTextLine($c, $nodes, $at, $type);
        }
        if ($c->inCell) {
            $this->prepareCellNode($nodes, $at, $path, $type, $c, $out);
        }
        $out .= $this->w->text->blankBefore($node);

        $this->spanAfterBang = $type === NodeType::Span && $this->followsBareBang($node, $out);

        return $c->inCell ? null : $firstFollowing;
    }

    /**
     * The first character written behind the node at `$at` past braced comments, `$next` at the end of the list.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return int
     */
    private function visibleNext(array $nodes, int $at, Context $c, int $next): int
    {
        $count = count($nodes);
        for ($k = $at + 1; $k < $count; $k++) {
            $left = $this->behindComment($nodes[$k]);
            if ($left !== '') {
                return $left === null ? $this->first($nodes[$k], $c) : Chars::at($left, 0);
            }
        }

        return $next;
    }

    /**
     * The last character that the source of a braced comment gives as text, or `$visible`.
     */
    private function visibleBehindComment(AstNode $comment, int $visible): int
    {
        $behind = (string)$this->behindComment($comment);

        return $behind === '' ? $visible : Chars::before($behind, strlen($behind));
    }

    /**
     * What the source of a braced comment gives as text: all behind the first closer in its value, without the comments
     * there (C2-W-059). Null for another node.
     */
    private function behindComment(AstNode $node): ?string
    {
        if (!$node instanceof Comment || !$this->isBracedComment($node)) {
            return null;
        }
        $at = strpos($node->value, Marks::COMMENT_CLOSE);

        $behind = $at === false ? '' : substr($node->value, $at + strlen(Marks::COMMENT_CLOSE)) . ' ' . Marks::COMMENT_CLOSE;

        return (string)preg_replace('/\{%.*?%\}/s', '', $behind);
    }

    /**
     * What the braced comments at an edge of a span give as text: that of the outermost one that gives any.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param bool $leading
     */
    private function leftOfComments(array $children, bool $leading): string
    {
        foreach ($leading ? $children : array_reverse($children) as $node) {
            $left = $this->behindComment($node);
            if ($left !== '') {
                return (string)$left;
            }
        }

        return '';
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     */
    private function characterBehind(array $nodes, int $at, Context $c, int $next): int
    {
        return $nodes[$at] instanceof Comment
            ? $this->nextWritten($nodes, $at, $c, $next) : $this->visibleNext($nodes, $at, $c, $next);
    }

    /**
     * @param mixed $following
     */
    private function followingLineTail(mixed $following): ?string
    {
        return $following instanceof AstNode ? $this->spanLineTail($following) : null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $out
     */
    private function prepareCellNode(array $nodes, int $at, string $path, ?NodeType $type, Context $c, string &$out): void
    {
        $this->loseGluedRun($nodes, $at, $path, $type);
        if (isset($this->w->wrapStarts[$path . '/' . $at])) {
            // C2-L-021: a fragment of a continuation row starts at this node; the joining space is the line break.
            $out = (str_ends_with($out, ' ') ? substr($out, 0, -1) : $out) . "\n";
            $c->last = 10;
            $c->lineStart = true;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Plan $plan
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $text
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $part
     * @param string $path
     * @param int $at
     * @param int $first
     */
    private function planInlinePart(
        Plan $plan,
        AstNode $node,
        int $first,
        int $at,
        string $path,
        string $part,
        Context $c,
        bool $text,
    ): void {
        if ($first !== $at && $plan->undecided === null) {
            $plan->undecided = 'code run';
        }
        if (!PlanModel::directContainer($node, $this->w->read)) {
            $partPath = $path . '/' . $first;
            if (!$text) {
                $this->w->planParts[$partPath] = $part;
            } elseif ($c->escapedAt !== []) {
                $this->w->planWrittenEscapes[$partPath] = $c->escapedAt;
            }
        } else {
            unset($this->w->planContents[$path . '/' . $first . '/children']);
        }
    }

    /**
     * C2-W-112, C2-W-117, C2-W-124: a backtick run glued to the closer of a span joins it, so the span reads on to the
     * next run of its own width, which may lie past several nodes (carve#6341). The content is read back from the
     * first glued closer on; a verbatim span that ends elsewhere than its spelling loses its value, or the node when it
     * reads as another type, and every node that starts inside such a span is lost.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array{0: array<int>, 1: array<int>, 2: array<int>} $parts Each written part: its offset in `$out`, its first and last node.
     * @param string $out
     * @param string $path
     *
     * @return void
     */
    private function readBack(array $nodes, array $parts, string $out, string $path): void
    {
        $glued = self::gluedPart($nodes, $parts, $out);
        if ($glued === null) {
            return;
        }
        [$offsets, $firsts, $lasts] = $parts;
        $base = $offsets[$glued];
        // A letter and a space first, so a long backtick run opens no fence and the spans stand mid-line.
        $read = (new ReadbackParse())->tree('x ' . substr($out, $base) . "\n", true)->children;
        if (count($read) !== 1 || !$read[0] instanceof Paragraph) {
            // Later content opens another block, so the run is predicted from the spans alone.
            foreach ($firsts as $first) {
                $this->loseGluedRun($nodes, $first, $path, Kinds::of($nodes[$first]));
            }

            return;
        }
        $children = $this->spansOf($read[0]);
        $c = 0;
        $lead = null;
        $count = count($offsets);
        for ($k = $glued; $k < $count; $k++) {
            $start = $offsets[$k];
            $first = $firsts[$k];
            $last = $lasts[$k];
            while (isset($children[$c]) && $base + $children[$c][2] - 2 <= $start) {
                $c++;
                $lead = null;
            }
            $type = Kinds::of($nodes[$first]);
            $typeName = $type->value ?? '';
            $child = $children[$c] ?? null;
            $field = $child === null ? (isset(self::VERBATIM[$typeName]) ? null : false) : self::taken(
                $type,
                $child,
                $start - $base + 2,
                ($offsets[$k + 1] ?? strlen($out)) - $base + 2,
                $lead,
            );
            if ($field === false) {
                continue;
            }
            $this->w->lose($path . '/' . $first, $typeName, $field);
            for ($member = $first + 1; $member <= $last; $member++) {
                $this->w->lose($path . '/' . $member, Kinds::name($nodes[$member]), null);
            }
        }
    }

    /**
     * The type, start and end of each inline of a read-back paragraph.
     *
     * @return list<array{string, int, int}>
     */
    private function spansOf(Paragraph $paragraph): array
    {
        $spans = [];
        foreach ($paragraph->children as $child) {
            if ($child instanceof AstNode) {
                $pos = $this->read->pos($child);
                $spans[] = [$child->type()->value, $pos->startOffset ?? -1, $pos->endOffset ?? -1];
            }
        }

        return $spans;
    }

    /**
     * The first part whose closing backtick the part behind it joins.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array{0: array<int>, 1: array<int>, 2: array<int>} $parts
     * @param string $out
     *
     * @return int|null
     */
    private static function gluedPart(array $nodes, array $parts, string $out): ?int
    {
        foreach ($parts[0] as $k => $start) {
            if (
                $k > 0 && ($out[$start] ?? '') === Atom::TICK && $out[$start - 1] === Atom::TICK
                && !self::escapedTick($nodes, $parts[2][$k - 1], $out, $start - 1)
            ) {
                return $k - 1;
            }
        }

        return null;
    }

    /**
     * C2-I-015: a backtick that a part other than a verbatim span ends with behind an odd run of backslashes is
     * escaped text, no closer a run behind it could join.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $last The last node of the part.
     * @param string $out
     * @param int $at The backtick in `$out`.
     */
    private static function escapedTick(array $nodes, int $last, string $out, int $at): bool
    {
        $lastType = Kinds::of($nodes[$last] ?? null);
        if ($lastType instanceof NodeType && isset(self::VERBATIM[$lastType->value])) {
            return false;
        }
        $run = 0;
        while ($at - $run > 0 && $out[$at - $run - 1] === Atom::ESCAPE) {
            $run++;
        }

        return $run % 2 === 1;
    }

    /**
     * What a written part from `$start` to `$end` loses when the reader puts its start in `$child`: false for nothing,
     * else the field it loses, or null for the node. `$lead` is the type of the part the child starts with.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param array{string, int, int} $child The type, start and end of a read-back inline.
     * @param int $start
     * @param int $end
     * @param \MarkupCarve\Carve\Ast\NodeType|null $lead
     *
     * @return string|false|null
     */
    private static function taken(?NodeType $type, array $child, int $start, int $end, ?NodeType &$lead): string|false|null
    {
        [$childType, $childStart, $childEnd] = $child;
        $read = $childStart <= $start && isset(self::VERBATIM[$childType]) ? $childType : null;
        $name = $type->value ?? '';
        if ($read !== null && $childStart === $start) {
            $lead = $type;
            if ($childEnd === $end && $read === $name) {
                return false;
            }

            return $read === $name ? 'value' : null;
        }
        if ($read !== null) {
            // A code run that ends in a raw span reads as that raw span.
            if ($read === 'raw_inline' && $type === NodeType::RawInline && $childEnd === $end && $lead === NodeType::Code) {
                return false;
            }

            return $type === NodeType::Text ? 'value' : null;
        }

        return isset(self::VERBATIM[$name]) ? null : false;
    }

    /**
     * C2-W-117: no parse gives an empty text. In a run of texts that holds other text it joins that (C2-A-040); a run
     * of only empty texts reads back as none, reported at its first node, and at the value of that where the run starts the
     * content. Content of nothing else, or ending in such a run, is the loss of its parent (`loseEmptyContent`,
     * `endsInLoneEmptyText`).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     *
     * @return void
     */
    private function loseLoneEmptyText(array $nodes, int $at, string $path): void
    {
        $before = $nodes[$at - 1] ?? null;
        if (($before instanceof AstNode) && $before instanceof ReadonlyText) {
            return;
        }
        $run = self::emptyTextRun($nodes, $at);
        if ($run === null || $run[1] === count($nodes) - 1 || self::onlyEmptyText($nodes)) {
            return;
        }
        $this->w->lose($path . '/' . $at, 'text', $run[0] === 0 ? 'value' : null);
    }

    /**
     * C2-W-117: content that ends in a run of only empty texts reads back without it; the parent reports it, as
     * carve-js and carve-rs do.
     *
     * @param mixed $children
     *
     * @return bool
     */
    public static function endsInLoneEmptyText(mixed $children): bool
    {
        if (!is_array($children) || $children === [] || self::onlyEmptyText($children)) {
            return false;
        }
        /** @var array<int, \MarkupCarve\Carve\Ast\Node> $children */
        $children = array_values($children);

        return self::emptyTextRun($children, count($children) - 1) !== null;
    }

    /**
     * The first and last index of the run of texts around `at` when all of them are empty.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     *
     * @return array{int, int}|null
     */
    private static function emptyTextRun(array $nodes, int $at): ?array
    {
        $node = $nodes[$at] ?? null;
        if (!$node instanceof ReadonlyText || $node->value !== '') {
            return null;
        }
        $empty = static fn (mixed $node): bool => $node instanceof ReadonlyText && $node->value === '';
        $first = $at;
        $last = $at;
        while (Kinds::of($nodes[$first - 1] ?? null) === NodeType::Text) {
            if (!$empty($nodes[--$first])) {
                return null;
            }
        }
        while (Kinds::of($nodes[$last + 1] ?? null) === NodeType::Text) {
            if (!$empty($nodes[++$last])) {
                return null;
            }
        }

        return [$first, $last];
    }

    /**
     * The line up to the first break of a following verbatim span, for the opener test of text before it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string|null
     */
    private function spanLineTail(AstNode $node): ?string
    {
        $type = $this->read->kind($node);
        if (!in_array($type, self::KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE, true)) {
            return null;
        }
        $value = $type === NodeType::Code ? (new CodeValue($this->read->value($node)))->joined() : $this->read->value($node);
        if (!str_contains($value, "\n")) {
            return null;
        }
        $prefix = match ($type) {
            NodeType::Math => $this->read->bool($node, 'display') === true ? Atom::DISPLAY : Atom::MATH,
            NodeType::LiteralInline => Atom::LITERAL,
            default => '',
        };
        $spelled = $prefix . $this->w->text->codeSpan($value);

        return substr($spelled, 0, (int)strpos($spelled, "\n"));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     *
     * @return void
     */
    private function setFollowingTextLine(Context $c, array $nodes, int $at, ?NodeType $type): void
    {
        if (!$this->multilineSpan($nodes[$at] ?? null, $type)) {
            return;
        }
        $c->lineAfterSpanEnds = true;
        $textOffset = 0;
        $probe = clone $c;
        $probe->lineStart = false;
        $probe->last = Atom::TICK_CODE;
        $probe->here = -1;
        $probe->writerState = null;
        $probe->hyphensBefore = 0;
        $probe->hyphenAfter = false;
        $probe->lastInContent = false;
        $probe->dotsBefore = 0;
        $probe->dotsAfter = 0;
        $probe->escapeFollowingPipeAt = -1;
        for ($i = $at + 1, $n = count($nodes); $i < $n; $i++) {
            $this->w->text->nodesReadBehindSpans++;
            $node = $nodes[$i];
            $nextType = Kinds::of($node);
            $spanSpelling = $this->simpleSpanSpelling($node);
            if (in_array($nextType, self::KINDS_SOFT_BREAK_HARD_BREAK, true)) {
                break;
            }
            if ($nextType === NodeType::Text) {
                $value = $this->read->str($node, 'value');
                $break = strpos($value, "\n");
                $fragment = $break === false ? $value : substr($value, 0, $break);
                $spelled = $this->w->text->escape($fragment, $probe, $break === false ? -1 : 10);
                $pipe = strrpos($fragment, Shape::PIPE);
                if ($pipe !== false) {
                    $c->lineAfterSpanPipeSource = strlen($c->lineAfterSpan) + (int)strrpos($spelled, Shape::PIPE);
                    $c->lineAfterSpanPipeText = $textOffset + $pipe;
                }
                $textOffset += strlen($value);
            } elseif ($spanSpelling !== null) {
                $spelled = $spanSpelling;
                $break = strpos($spelled, "\n");
                if ($break !== false) {
                    $spelled = substr($spelled, 0, $break);
                }
            } else {
                $c->lineAfterSpanEnds = false;

                break;
            }
            $c->lineAfterSpan .= $spelled;
            if ($spelled !== '') {
                $probe->last = Chars::before($spelled, strlen($spelled));
            }
            if ($break !== false) {
                break;
            }
        }
    }

    private function multilineSpan(mixed $node, ?NodeType $type): bool
    {
        if (!$node instanceof AstNode || !in_array($type, self::KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE, true)) {
            return false;
        }
        $value = $this->read->value($node);
        if (!str_contains($value, "\n")) {
            return false;
        }

        // A code span without its blank lines may be written on one line.
        return $type !== NodeType::Code || str_contains((new CodeValue($value))->joined(), "\n");
    }
}
