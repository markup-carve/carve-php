<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @internal
 */
trait InlineRules3
{
    /**
     * C2-A-161: a supplied text run can split the caret from the blanks before a hard break.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function splitCaretTail(array $nodes, int $at, Context $c): ?string
    {
        if (!$c->lineStart || $c->inCaption || !($nodes[$at + 1] ?? null) instanceof ReadonlyText) {
            return null;
        }
        $value = $this->read->value($nodes[$at]);
        if (!str_starts_with($value, Shape::CAPTION)) {
            return null;
        }
        $tail = '';
        while (($next = $nodes[++$at] ?? null) instanceof ReadonlyText) {
            $tail .= $next->value;
        }

        return Kinds::of($next) === NodeType::HardBreak && preg_match('/^ [ \t]*$/D', substr($value, 1) . $tail) === 1
            ? $tail . '\\' : null;
    }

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
    private const KINDS_SPAN_RAW_INLINE_COMMENT_CRITIC_COMMENT = [
        NodeType::Span,
        NodeType::RawInline,
        NodeType::Comment,
        NodeType::CriticComment,
    ];

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string|null
     */
    private function simpleSpanSpelling(Node $node): ?string
    {
        $type = $this->read->kind($node);
        if (!in_array($type, self::KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE, true)) {
            return null;
        }
        $prefix = match ($type) {
            NodeType::Math => $this->read->bool($node, 'display') === true ? Atom::DISPLAY : Atom::MATH,
            NodeType::LiteralInline => Atom::LITERAL,
            default => '',
        };

        $value = $this->read->value($node);

        return $prefix . $this->w->text->codeSpan($type === NodeType::Code ? (new CodeValue($value))->joined() : $value)
            . ($type === NodeType::RawInline ? Position::RAW_SUFFIX . ($this->read->str($node, 'format')) . '}' : '');
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     *
     * @return bool
     */
    private function followsLineComment(array $nodes, int $at): bool
    {
        $prior = $nodes[$at - 2] ?? null;
        $break = $nodes[$at - 1] ?? null;

        return ($break instanceof Node) && $break instanceof SoftBreak
            && ($prior instanceof Node) && $prior instanceof Comment
            && $this->read->string($prior, 'form') === 'line';
    }

    /**
     * Writes the node at `$at` of a list. C2-W-069: a text that ends in `{` before emphasis or strong reads the first
     * character of the form the node takes, so it is written again once the node comes out braced.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param string $out What the list wrote so far.
     * @param array{0: int, 1: int, 2: \MarkupCarve\Carve\Writer\Context}|null $redo Where the text before stands in
     *   `$out`, and the context it was written in.
     * @param int|null $first The first character of the following node, where the caller read it.
     *
     * @return string
     */
    private function listed(
        array $nodes,
        int $at,
        string $path,
        Context $c,
        int $next,
        string &$out,
        ?array &$redo,
        ?int $first = null,
    ): string {
        $node = $nodes[$at];
        $following = $nodes[$at + 1] ?? null;
        $followingType = Kinds::of($following);
        $c->beforeSoftBreak = $followingType === NodeType::SoftBreak;
        $c->beforeHardBreak = $followingType === NodeType::HardBreak;
        $after = ($following instanceof Node) ? $first ?? $this->first($following, $c) : $next;
        // C2-W-069, left to right: of two glued spans of one kind, the later one takes the braced form. An empty span
        // writes nothing, so nothing glues to it.
        $type = $this->read->kind($node);
        if ($type === NodeType::Text) {
            $c->lineTail = $this->followingLineTail($following) ?? $this->splitCaretTail($nodes, $at, $c);
            $after = $following === null ? $after : $this->behindText($nodes, $at, $c, $after, $next);
        }
        if (
            isset(self::PAIRED[$type->value ?? '']) && $followingType === $type && ($following instanceof Node)
            && $this->read->childList($following) !== []
        ) {
            $after = Marks::LBRACE_CODE;
        }
        // Only a no-break space and the end of the list can change the character here.
        if ($next === -1 || $after === -1 || $node instanceof NonBreakingSpace) {
            $after = $this->lineEdge($nodes, $at, $c, $after, $next);
        }
        $retry = $type === NodeType::Text && isset(self::PAIRED[$followingType->value ?? ''])
            && str_ends_with($this->read->value($node), Marks::LBRACE);
        $snapshot = null;
        if ($retry) {
            // The replay never reads the run log; a shared one would be copied in full on the next append.
            $log = $c->runLog;
            $c->runLog = [];
            $snapshot = clone $c;
            $c->runLog = $log;
            unset($log);
        }
        $part = $this->node($nodes, $at, $path . '/' . $at, $c, $after);
        $this->loseLengtheningText($node, $type, $path, $at, $following);
        if ($redo !== null && str_starts_with($part, Marks::LBRACE)) {
            $out = $this->replayBeforeBrace($nodes, $path, $at, $out, $redo);
        }
        $redo = $snapshot === null ? null : [strlen($out), strlen($part), $snapshot];

        return $part;
    }

    /**
     * The first character behind the text at `$at`, `$after` unless small caps or a no-break space there write another one.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $after
     * @param int $next
     */
    private function behindText(array $nodes, int $at, Context $c, int $after, int $next): int
    {
        return match (Kinds::of($nodes[$at + 1] ?? null)) {
            NodeType::SmallCaps => $after === 10 ? $this->beforeInnerBreak($nodes[$at], $c) : $after,
            NodeType::NonBreakingSpace => $this->beforeNoBreakSpace($nodes, $at + 1, $c, $after, $next),
            NodeType::Text => !$c->inCell && in_array($after, [32, 9, 13], true)
                ? $this->beforeBlanks($nodes, $at, $c, $after, $next) : $after,
            default => $after,
        };
    }

    /**
     * C2-W-151: the texts of blanks behind a text go where they end the line, so the blanks that end the text go too. The
     * line ending takes a CR there (C2-W-016).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $after
     * @param int $next
     */
    private function beforeBlanks(array $nodes, int $at, Context $c, int $after, int $next): int
    {
        if (!str_ends_with($this->read->value($nodes[$at]), ' ') && !str_ends_with($this->read->value($nodes[$at]), "\t")) {
            return $after;
        }
        if ($this->blankRun === null || $at >= $this->blankRun[1] || $at < $this->blankRun[2] || $this->blankRun[0] !== $nodes) {
            $this->blankRun = [$nodes, $this->behindBlanks($nodes, $at + 1, $c->inCell || $c->inSnippet), $at];
        }
        $beyond = $nodes[$this->blankRun[1]] ?? null;
        $end = $beyond === null ? $next : ($beyond instanceof SoftBreak ? 10 : $after);

        return ($end === 10 && !$c->bareBreaks) || ($end === -1 && !$c->openEnd) ? $end : $after;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param bool $cr Whether no line ending takes a CR here: one is taken already, or it is data.
     */
    private function behindBlanks(array $nodes, int $at, bool $cr): int
    {
        while (
            ($nodes[$at] ?? null) instanceof ReadonlyText && !$this->read->hasAny($nodes[$at], LineEndBlanks::KEEPING_FIELDS)
        ) {
            $rest = trim($this->read->value($nodes[$at]), " \t");
            if ($rest !== '' && ($cr || $rest !== "\r")) {
                break;
            }
            $cr = $cr || $rest !== '';
            $at++;
        }

        return $at;
    }

    /**
     * C2-W-117: a text keeps its blanks before small caps, also where their content starts with a break. Outside a
     * cell the break takes a carriage return.
     */
    private function beforeInnerBreak(Node $node, Context $c): int
    {
        return !$c->inCell && str_ends_with($this->read->value($node), "\r") ? 10 : Marks::LBRACE_CODE;
    }

    /**
     * The first character of the no-break space at `$at`: `$escaped`, or U+00A0 itself at a line end (C2-W-022).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $escaped
     * @param int $next
     */
    private function beforeNoBreakSpace(array $nodes, int $at, Context $c, int $escaped, int $next): int
    {
        $following = $nodes[$at + 1] ?? null;
        $after = $following instanceof Node ? $this->first($following, $c) : $next;
        $hardBreak = $following instanceof HardBreak;

        return $this->spellsNoBreakSpace($c, $this->lineEdge($nodes, $at, $c, $after, $next), $hardBreak) ? $escaped : 0xA0;
    }

    /**
     * An empty text contributes no following byte. A run of empty siblings is visited only
     * from the preceding CR and its space, so checking the line boundary stays linear.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $next
     * @param int $after
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $at
     */
    private function lineEdge(array $nodes, int $at, Context $c, int $after, int $next): int
    {
        $node = $nodes[$at];
        // A terminal hard break is always an explicit backslash, including in a bare-break block.
        if ($next === -1 && $this->terminalHardBreak($nodes, $at + 1, $c)) {
            return Atom::ESCAPE_CODE;
        }
        if ($node instanceof NonBreakingSpace) {
            return $this->behindSpace($nodes, $at, $c, $after, $next);
        }
        if (!($after === -1 && $node instanceof ReadonlyText && str_ends_with(rtrim($node->value, " \t"), "\r"))) {
            return $after;
        }
        $index = $this->behindEmptyTexts($nodes, $at + 1);
        $beyond = $nodes[$index] ?? null;
        if ($c->inCell && $beyond instanceof SoftBreak) {
            return 32;
        }
        if ($next === -1 && $this->terminalHardBreak($nodes, $index, $c)) {
            return Atom::ESCAPE_CODE;
        }
        if ($beyond instanceof ReadonlyText && $beyond->value === '') {
            return Marks::LBRACE_CODE;
        }

        return $beyond === null ? $next : $this->first($beyond, $c);
    }

    /**
     * `lineEdge()` for the no-break space at `$at`: -1 or a line feed where its line ends.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $after
     * @param int $next
     */
    private function behindSpace(array $nodes, int $at, Context $c, int $after, int $next): int
    {
        if (!$c->inCell && $this->opensWithCrLf($nodes, $at + 1)) {
            return 10;
        }
        $beyond = $nodes[$this->behindEmptyTexts($nodes, $at + 2)] ?? null;
        if ($after === -1) {
            $after = $beyond === null ? $next : $this->first($beyond, $c);
        }

        return $this->spaceAtLineEnd($nodes[$at + 1] ?? null, $beyond, $c, $next) ? -1 : $after;
    }

    /**
     * The index of the first node from `$at` on that is no empty text without attributes.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    private function behindEmptyTexts(array $nodes, int $at): int
    {
        while (($nodes[$at] ?? null) instanceof ReadonlyText && $nodes[$at]->value === '' && BraceBlock::of($nodes[$at]) === '') {
            $at++;
        }

        return $at;
    }

    /**
     * Whether the text that starts at `$at` opens with a CR that its line feed takes, over empty texts and in small caps.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    private function opensWithCrLf(array $nodes, int $at): bool
    {
        $at = $this->behindEmptyTexts($nodes, $at);
        $node = $nodes[$at] ?? null;
        if ($node instanceof SmallCaps) {
            return $this->opensWithCrLf($this->read->childList($node), 0);
        }
        if (!$node instanceof ReadonlyText || preg_match('/^\r[ \t]*(\n|$)/D', $node->value, $match) !== 1) {
            return false;
        }
        $behind = $nodes[$at + 1] ?? null;

        return $match[1] !== '' || ($behind instanceof ReadonlyText && str_starts_with($behind->value, "\n"));
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function terminalHardBreak(array $nodes, int $at, Context $c): bool
    {
        return $c->bareBreaks && $at + 1 === count($nodes) && $nodes[$at] instanceof HardBreak;
    }

    /**
     * C2-W-016, C2-W-022: if LF consumes the only character after a space escape, the space
     * is already at the line boundary. A closing pipe or inline delimiter keeps the CR inside.
     */
    private function spaceAtLineEnd(?Node $following, ?Node $beyond, Context $c, int $next): bool
    {
        if ($c->inCell || !$following instanceof ReadonlyText || $following->attrs !== null || $following->lang !== null) {
            return false;
        }
        $end = $beyond instanceof SoftBreak ? 10 : $next;

        return ($beyond === null || $beyond instanceof SoftBreak) && ($end === -1 || $end === 10)
            && $this->trimLineEnd($following->value, $c, $end) === "\r";
    }

    /**
     * The text before a part that came out braced is written again with `{` behind it.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param int $at
     * @param string $out
     * @param array{int, int, \MarkupCarve\Carve\Writer\Context} $redo Where the text stands in `out`, and its context.
     */
    private function replayBeforeBrace(array $nodes, string $path, int $at, string $out, array $redo): string
    {
        [$from, $length, $text] = $redo;
        // The replay revisits the same first-line lookahead with the next node now known. A group write and a traced
        // write keep their trace, so the replayed text leaves its escapes to the rounds as the first write did.
        if ($text->writerState !== null && $text->writerState->repairTrace === null) {
            if ($this->w->text->group->active()) {
                $this->w->text->group->diverge();
            } else {
                $text->writerState = null;
            }
        }
        $prior = $nodes[$at - 1] ?? null;
        if (!$prior instanceof Node) {
            return $out;
        }
        $again = $this->node($nodes, $at - 1, $path . '/' . ($at - 1), $text, Marks::LBRACE_CODE);

        return substr_replace($out, $again, $from, $length);
    }

    /**
     * C2-A-069: inside a line of a line block every line ending ends the line, so a soft break, and a hard break before
     * more content, splits the line. The bare line ending is the nearest form (C2-W-117). A break before a soft break
     * leaves an empty line, which `BlankLines` reports.
     */
    private function loseBreakInLine(NodeType $type, string $path, Context $c, int $next): void
    {
        if ($c->inLineBlock && !$c->inCell && $next !== -1 && !$c->beforeSoftBreak) {
            $this->w->lose($path, $type->value, null);
        }
    }

    /**
     * C2-I-114: the dots each node starts the spelling with, counting those of the nodes behind it when it is all dots.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, int>
     */
    private function dotsAhead(array $nodes): array
    {
        $ahead = [];
        $run = 0;
        for ($at = count($nodes) - 1; $at >= 0; $at--) {
            $spelled = $this->spelledDots($nodes[$at]);
            $lead = $spelled === null ? 0 : strspn($spelled, '.');
            $run = $spelled !== null && $lead === strlen($spelled) ? $lead + $run : $lead;
            // Only the runs: the reader takes a missing index as none, and a long paragraph has few (carve-php#5722).
            if ($run !== 0) {
                $ahead[$at] = $run;
            }
        }

        return $ahead;
    }

    /**
     * The dots a written node ends its spelling with, counting those before it when it is all dots.
     *
     * @param mixed $node
     * @param int $before
     *
     * @return int
     */
    private function dotsAfter(mixed $node, int $before): int
    {
        $spelled = $this->spelledDots($node);
        if ($spelled === null || $spelled === '') {
            return 0;
        }
        $run = strlen($spelled) - strlen(rtrim($spelled, '.'));

        return $run === strlen($spelled) ? $before + $run : $run;
    }

    /**
     * The text of a text node or the spelling of an atom, where a dot run can go on through it.
     *
     * @param mixed $node
     *
     * @return string|null
     */
    private function spelledDots(mixed $node): ?string
    {
        if (!$node instanceof Node) {
            return null;
        }
        if ($node instanceof ReadonlyText) {
            return $this->read->value($node);
        }

        return $this->read->has($node, 'attrs') ? null : $this->atom($node);
    }

    /**
     * C2-I-026: a braced comment counts as nothing for its neighbors.
     *
     * @param mixed $node
     *
     * @return bool
     */
    private function isBracedComment(mixed $node): bool
    {
        return $node instanceof Node && $node instanceof Comment
            && $this->read->string($node, 'form') === Position::COMMENT_FORM;
    }

    /**
     * Whether a text node follows the node at `$at` in `$nodes`, past braced comments.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    private function textFollows(array $nodes, int $at): bool
    {
        $k = $at + 1;
        while ($this->isBracedComment($nodes[$k] ?? null)) {
            $k++;
        }

        return ($nodes[$k] ?? null) instanceof Node
            && $nodes[$k] instanceof ReadonlyText;
    }

    /**
     * The first character written behind the node at `$at` past nodes written as nothing, `$next` at the end of the list.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     */
    private function nextWritten(array $nodes, int $at, Context $c, int $next): int
    {
        while (isset($nodes[++$at])) {
            $first = $this->first($nodes[$at], $c);
            if ($first !== -1) {
                return $first;
            }
        }

        return $next;
    }

    /**
     * C2-W-093: the content of a node flattened as the leaf is, where a text of it holds a `/` or a `*`.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param int $next The first character written behind the content.
     *
     * @return array{
     *     flat: string,
     *     at: array<string, int>,
     *     types: array<int, \MarkupCarve\Carve\Ast\NodeType|null>,
     *     nodes: array<int, \MarkupCarve\Carve\Ast\Node>,
     *     next: int
     * }|null
     */
    private function siblingFlat(array $nodes, string $path, int $next): ?array
    {
        // Most lists hold no mark, and the keys below are as long as the path.
        $marks = false;
        foreach ($nodes as $node) {
            if (
                ($node instanceof ReadonlyText)
                && strpbrk($this->read->value($node), Marks::BARE_MARKS) !== false
            ) {
                $marks = true;

                break;
            }
        }
        if (!$marks) {
            return null;
        }
        $flat = '';
        $at = [];
        $types = [];
        $held = [];
        $marks = false;
        foreach ($nodes as $k => $node) {
            $type = $this->read->kind($node);
            if ($type === NodeType::Text) {
                $value = $this->read->str($node, 'value');
                $marks = $marks || strpbrk($value, Marks::BARE_MARKS) !== false;
                $at[$path . '/' . $k] = strlen($flat);
                $flat .= $value;
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $flat .= "\n";
            } else {
                $types[strlen($flat)] = $type;
                $held[strlen($flat)] = $node;
                $flat .= "\0";
            }
        }

        return $marks ? ['flat' => $flat, 'at' => $at, 'types' => $types, 'nodes' => $held, 'next' => $next] : null;
    }

    /**
     * The leaf whose backtick plan the texts of `$nodes` read: these nodes, or inside a bracket the leaf around it,
     * whose verbatim nodes the bracketed text cannot plan without (C2-W-088).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return void
     */
    private static function startLeaf(array $nodes, string $path, Context $c): void
    {
        if ($c->inBracket && $c->tickPlan !== null) {
            return;
        }
        $c->leafNodes = $nodes;
        $c->leafPath = $path;
        if (!$c->inBracket) {
            $c->leafBraces = null;
        }
        $c->tickPlan = null;
        $c->tickForced = [];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return void
     */
    private function flatten(array $nodes, string $path, Context $c): void
    {
        foreach ($nodes as $at => $node) {
            $type = $this->read->kind($node);
            if ($type === NodeType::Text) {
                $c->flatAt[$path . '/' . $at] = strlen((string)$c->flat);
                $c->flat .= $this->read->str($node, 'value');
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $c->flat .= "\n";
            } else {
                $c->flatTypes[strlen((string)$c->flat)] = $type;
                $offset = strlen((string)$c->flat);
                $c->flatFirst[$offset] = $this->first($node, $c);
                $atom = !$this->read->has($node, 'attrs') ? $this->atom($node) : null;
                if ($atom !== null) {
                    $c->flatAtoms[$offset] = $atom;
                }
                if ($atom === null) {
                    $c->flatNodes[$offset] = $node;
                }
                $c->flatBraces[$offset] = $atom === null && ($this->read->has($node, 'attrs')
                    || in_array($type, self::KINDS_SPAN_RAW_INLINE_COMMENT_CRITIC_COMMENT, true)
                    || !isset(self::FIRST[$type->value ?? '']));
                $c->flat .= "\0";
            }
        }
    }

    /**
     * Every string a node holds, its own fields and those of its descendants, each closed by `\0`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string
     */
    public static function strings(Node $node): string
    {
        $fields = (new ReadonlyInput(kinds: true, nodeIds: false))->subtree($node);
        $out = '';
        array_walk_recursive($fields, function (mixed $v) use (&$out): void {
            if (is_string($v)) {
                $out .= $v . "\0";
            }
        });

        return $out;
    }

    /**
     * The text a node holds outside brackets and outside nodes of `$mark`, each text closed by `\0`: where its closers of
     * `$mark` are written bare (C2-I-055).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     *
     * @return string
     */
    public static function openText(Node $node, string $mark): string
    {
        $read = new NodeRead();
        $type = $read->kind($node);
        if ($type === NodeType::Text) {
            return $read->value($node) . "\0";
        }
        $name = $type->value ?? '';
        if (in_array($type, self::BARRIERS, true) || (self::BRACED[$name] ?? self::PAIRED[$name] ?? '') === $mark) {
            return '';
        }
        $out = '';
        foreach ($read->childList($node) as $child) {
            $out .= self::openText($child, $mark);
        }

        return $out;
    }

    /**
     * The open texts (`openText()`) of `$nodes`, or null where one of them is a pair of `$mark`, whose bare spelling may
     * hold a closer of that mark (C2-I-057).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $mark
     */
    public static function laterOpenText(array $nodes, string $mark): ?string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (self::spellsBareMark($node, $mark)) {
                return null;
            }
            $out .= self::openText($node, $mark);
        }

        return $out;
    }

    /**
     * Whether `$node` is or holds, outside brackets, an emphasis or strong of `$mark`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     */
    private static function spellsBareMark(Node $node, string $mark): bool
    {
        $read = new NodeRead();
        $type = $read->kind($node);
        if ((self::PAIRED[$type->value ?? ''] ?? '') === $mark) {
            return true;
        }
        if (in_array($type, self::BARRIERS, true)) {
            return false;
        }
        foreach ($read->childList($node) as $child) {
            if (self::spellsBareMark($child, $mark)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The mark a bare form of the type ends with, or null.
     *
     * @param string $type
     *
     * @return string|null
     */
    public static function bareMark(string $type): ?string
    {
        return self::PAIRED[$type] ?? null;
    }

    /**
     * The mark of a paired or braced span, whose content the writer writes at the path of its `children`.
     *
     * @param string $type
     *
     * @return string|null
     */
    public static function spanMark(string $type): ?string
    {
        return self::PAIRED[$type] ?? self::BRACED[$type] ?? null;
    }

    /**
     * Whether the writer knows how the type is spelled, so the brace test of `Text` can read past it.
     *
     * @param string $type
     *
     * @return bool
     */
    public static function known(string $type): bool
    {
        return isset(self::FIRST[$type]) || isset(self::BRACED[$type]) || isset(self::PAIRED[$type])
            || in_array($type, ['comment', 'critic_comment', 'hard_break', 'smart_punctuation', 'abbreviation'], true);
    }

    /**
     * C2-W-112: code spans with nothing between them are written as one span; each span behind the first is reported.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array{0: string, 1: int}
     */
    private function codeRun(array $nodes, int $at, string $path, Context $c): array
    {
        $value = '';
        $end = $at;
        $last = null;
        while (($span = $nodes[$end] ?? null) instanceof Code) {
            if ($end > $at) {
                $this->w->lose($path . '/' . $end, NodeType::Code->value, null);
            }
            $value .= $span->value;
            $last = $span;
            $end++;
            if (BraceBlock::of($span) !== '') {
                break;
            }
        }
        $value = (new CodeValue($value))->joined();
        if ($nodes[$at] instanceof Code) {
            $this->codeValue($nodes[$at], $path . '/' . $at, $c, $value);
        }
        $out = $this->w->text->codeSpan($value) . ($last === null ? '' : BraceBlock::of($last, ['pipes' => $c->inCell]));
        $this->moved($c, $out);

        return [$out, $end - 1];
    }
}
