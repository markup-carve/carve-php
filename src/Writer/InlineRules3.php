<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait InlineRules3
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
    private const KINDS_SPAN_RAW_INLINE_COMMENT_CRITIC_COMMENT = [
        NodeType::Span,
        NodeType::RawInline,
        NodeType::Comment,
        NodeType::CriticComment,
    ];

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return string|null
     */
    private function simpleSpanSpelling(Node|array $node): ?string
    {
        $type = $this->read->kind($node);
        if (!in_array($type, self::KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE, true)) {
            return null;
        }
        $prefix = match ($type) {
            NodeType::Math => $this->read->bool($node, 'display') === true ? '$$' : '$',
            NodeType::LiteralInline => '!',
            default => '',
        };

        return $prefix . $this->w->text->codeSpan($this->read->value($node))
            . ($type === NodeType::RawInline ? '{=' . ($this->read->str($node, 'format')) . '}' : '');
    }

    /**
     * @param array<mixed> $nodes
     * @param int $at
     *
     * @return bool
     */
    private function followsLineComment(array $nodes, int $at): bool
    {
        $prior = $nodes[$at - 2] ?? null;
        $break = $nodes[$at - 1] ?? null;

        return ($break instanceof Node || is_array($break)) && $this->read->is($break, NodeType::SoftBreak)
            && ($prior instanceof Node || is_array($prior)) && $this->read->is($prior, NodeType::Comment)
            && $this->read->string($prior, 'form') === 'line';
    }

    /**
     * Writes the node at `$at` of a list. C2-W-069: a text that ends in `{` before emphasis or strong reads the first
     * character of the form the node takes, so it is written again once the node comes out braced.
     *
     * @param array<mixed> $nodes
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
        if (!$node instanceof Node && !is_array($node)) {
            return '';
        }
        $following = $nodes[$at + 1] ?? null;
        $followingType = Kinds::of($following);
        $c->beforeSoftBreak = $followingType === NodeType::SoftBreak;
        $c->beforeHardBreak = $followingType === NodeType::HardBreak;
        $after = ($following instanceof Node || is_array($following)) ? $first ?? $this->first($following, $c) : $next;
        // C2-W-069, left to right: of two glued spans of one kind, the later one takes the braced form. An empty span
        // writes nothing, so nothing glues to it.
        $type = $this->read->kind($node);
        if ($type === NodeType::Text) {
            $c->lineTail = $this->followingLineTail($following);
        }
        if (
            isset(self::PAIRED[$type->value ?? '']) && $followingType === $type && ($following instanceof Node || is_array($following))
            && $this->read->childList($following) !== []
        ) {
            $after = 0x7B;
        }
        $retry = $type === NodeType::Text && isset(self::PAIRED[$followingType->value ?? ''])
            && str_ends_with($this->read->value($node), '{');
        $snapshot = null;
        if ($retry) {
            // The replay never reads the run log; a shared one would be copied in full on the next append.
            $log = $c->runLog;
            $c->runLog = [];
            $snapshot = clone $c;
            $c->runLog = $log;
            unset($log);
        }
        $part = $this->node($node, $path . '/' . $at, $c, $after, $nodes[$at - 1] ?? null);
        $this->loseLengtheningText($node, $type, $path, $at, $following);
        if ($redo !== null && str_starts_with($part, '{')) {
            $out = $this->replayBeforeBrace($nodes, $path, $at, $out, $redo);
        }
        $redo = $snapshot === null ? null : [strlen($out), strlen($part), $snapshot];

        return $part;
    }

    /**
     * The text before a part that came out braced is written again with `{` behind it.
     *
     * @param array<mixed> $nodes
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
        if (!$prior instanceof Node && !is_array($prior)) {
            return $out;
        }
        $again = $this->node($prior, $path . '/' . ($at - 1), $text, 0x7B, $nodes[$at - 2] ?? null);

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
     * @param array<mixed> $nodes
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
        if (!$node instanceof Node && !is_array($node)) {
            return null;
        }
        if ($this->read->is($node, NodeType::Text)) {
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
        return ($node instanceof Node || is_array($node)) && $this->read->is($node, NodeType::Comment)
            && $this->read->string($node, 'form') === 'braced';
    }

    /**
     * Whether a text node follows the node at `$at` in `$nodes`, past braced comments.
     *
     * @param array<mixed> $nodes
     * @param int $at
     */
    private function textFollows(array $nodes, int $at): bool
    {
        $k = $at + 1;
        while ($this->isBracedComment($nodes[$k] ?? null)) {
            $k++;
        }

        return (($nodes[$k] ?? null) instanceof Node || is_array($nodes[$k] ?? null))
            && $this->read->is($nodes[$k], NodeType::Text);
    }

    /**
     * The first character written behind the node at `$at` past braced comments, `$next` at the end of the list.
     *
     * @param array<mixed> $nodes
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
            if (($nodes[$k] instanceof Node || is_array($nodes[$k])) && !$this->isBracedComment($nodes[$k])) {
                return $this->first($nodes[$k], $c);
            }
        }

        return $next;
    }

    /**
     * C2-W-093: the content of a node flattened as the leaf is, where a text of it holds a `/` or a `*`.
     *
     * @param array<mixed> $nodes
     * @param string $path
     * @param int $next The first character written behind the content.
     *
     * @return array{
     *     flat: string,
     *     at: array<string, int>,
     *     types: array<int, \MarkupCarve\Carve\Ast\NodeType|null>,
     *     nodes: array<int, \MarkupCarve\Carve\Ast\Node|array<mixed>>,
     *     next: int
     * }|null
     */
    private function siblingFlat(array $nodes, string $path, int $next): ?array
    {
        // Most lists hold no mark, and the keys below are as long as the path.
        $marks = false;
        foreach ($nodes as $node) {
            if (
                (($node instanceof Node || is_array($node)) && $this->read->is($node, NodeType::Text))
                && strpbrk($this->read->value($node), '/*') !== false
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
            $type = $this->read->kind($node instanceof Node || is_array($node) ? $node : null);
            if ($type === NodeType::Text) {
                $value = $this->read->str($node instanceof Node || is_array($node) ? $node : null, 'value');
                $marks = $marks || strpbrk($value, '/*') !== false;
                $at[$path . '/' . $k] = strlen($flat);
                $flat .= $value;
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $flat .= "\n";
            } else {
                $types[strlen($flat)] = $type;
                $held[strlen($flat)] = $node instanceof Node || is_array($node) ? $node : [];
                $flat .= "\0";
            }
        }

        return $marks ? ['flat' => $flat, 'at' => $at, 'types' => $types, 'nodes' => $held, 'next' => $next] : null;
    }

    /**
     * The leaf whose backtick plan the texts of `$nodes` read: these nodes, or inside a bracket the leaf around it,
     * whose verbatim nodes the bracketed text cannot plan without (C2-W-088).
     *
     * @param array<mixed> $nodes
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
     * @param array<mixed> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return void
     */
    private function flatten(array $nodes, string $path, Context $c): void
    {
        foreach ($nodes as $at => $node) {
            $typed = $node instanceof Node || is_array($node);
            $type = $this->read->kind($typed ? $node : null);
            if ($type === NodeType::Text) {
                $c->flatAt[$path . '/' . $at] = strlen((string)$c->flat);
                $c->flat .= $this->read->str($typed ? $node : null, 'value');
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $c->flat .= "\n";
            } else {
                $c->flatTypes[strlen((string)$c->flat)] = $type;
                $offset = strlen((string)$c->flat);
                $c->flatFirst[$offset] = $typed ? $this->first($node, $c) : -1;
                $atom = $typed && !$this->read->has($node, 'attrs') ? $this->atom($node) : null;
                if ($atom !== null) {
                    $c->flatAtoms[$offset] = $atom;
                }
                if ($atom === null && $typed) {
                    $c->flatNodes[$offset] = $node;
                }
                $c->flatBraces[$offset] = $atom === null && (!$typed || $this->read->has($node, 'attrs')
                    || in_array($type, self::KINDS_SPAN_RAW_INLINE_COMMENT_CRITIC_COMMENT, true)
                    || !isset(self::FIRST[$type->value ?? '']));
                $c->flat .= "\0";
            }
        }
    }

    /**
     * Every string a node holds, its own fields and those of its descendants, each closed by `\0`.
     *
     * @param array<mixed> $node
     *
     * @return string
     */
    public static function strings(Node|array $node): string
    {
        if ($node instanceof Node) {
            $node = (new ReadonlyInput(kinds: true, nodeIds: false))->subtree($node);
        }
        $out = '';
        array_walk_recursive($node, function (mixed $v) use (&$out): void {
            if (is_string($v)) {
                $out .= $v . "\0";
            }
        });

        return $out;
    }

    /**
     * Whether one of `strings()` of `$node` holds `$mark`, a single character, without building them.
     *
     * @param array<mixed> $node
     * @param string $mark
     * @param string|null $skip A field of `$node` itself left out.
     *
     * @return bool
     */
    public static function holds(Node|array $node, string $mark, ?string $skip = null): bool
    {
        if ($node instanceof Node) {
            return (new NodeRead())->textHolds($node, $mark, $skip);
        }
        foreach ($node as $key => $value) {
            if ($key === $skip) {
                continue;
            }
            $value = $value instanceof BackedEnum ? $value->value : $value;
            if (
                is_string($value) ? str_contains($value, $mark)
                : ($value instanceof Node || is_array($value)) && self::holds($value, $mark)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text a node holds outside brackets and outside nodes of `$mark`, each text closed by `\0`: where its closers of
     * `$mark` are written bare (C2-I-055).
     *
     * @param array<mixed> $node
     * @param string $mark
     *
     * @return string
     */
    public static function openText(Node|array $node, string $mark): string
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
     * @param array<mixed> $nodes
     * @param string $mark
     */
    public static function laterOpenText(array $nodes, string $mark): ?string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (!$node instanceof Node && !is_array($node)) {
                continue;
            }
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
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $mark
     */
    private static function spellsBareMark(Node|array $node, string $mark): bool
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
     * @param array<mixed> $nodes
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
        $last = [];
        while (($span = $nodes[$end] ?? null) instanceof Node || is_array($span)) {
            if (!$this->read->is($span, NodeType::Code)) {
                break;
            }
            if ($end > $at) {
                $this->w->lose($path . '/' . $end, NodeType::Code->value, null);
            }
            $value .= $this->read->str($span, 'value');
            $last = $span;
            $end++;
            if (BraceBlock::of($span) !== '') {
                break;
            }
        }
        $out = $this->w->text->codeSpan($value) . BraceBlock::of($last, ['pipes' => $c->inCell]);
        $this->moved($c, $out);

        return [$out, $end - 1];
    }
}
