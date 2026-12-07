<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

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
     * @param array<mixed> $node
     *
     * @return string|null
     */
    private function simpleSpanSpelling(array $node): ?string
    {
        $type = $node['type'] ?? null;
        if (!in_array($type, self::KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE, true)) {
            return null;
        }
        $prefix = match ($type) {
            NodeType::Math => ($node['display'] ?? false) === true ? '$$' : '$',
            NodeType::LiteralInline => '!',
            default => '',
        };

        return $prefix . $this->w->text->codeSpan(self::str($node, 'value'))
            . ($type === NodeType::RawInline ? '{=' . self::str($node, 'format') . '}' : '');
    }

    /**
     * @param array<mixed> $nodes
     * @param int $at
     *
     * @return bool
     */
    private static function followsLineComment(array $nodes, int $at): bool
    {
        $prior = $nodes[$at - 2] ?? null;
        $break = $nodes[$at - 1] ?? null;

        return is_array($break) && ($break['type'] ?? null) === NodeType::SoftBreak
            && is_array($prior) && ($prior['type'] ?? null) === NodeType::Comment && ($prior['form'] ?? '') === 'line';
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
        $node = (array)$nodes[$at];
        $following = $nodes[$at + 1] ?? null;
        $followingType = Kinds::of($following);
        $c->beforeSoftBreak = $followingType === NodeType::SoftBreak;
        $c->beforeHardBreak = $followingType === NodeType::HardBreak;
        $after = is_array($following) ? $first ?? self::first($following, $c) : $next;
        // C2-W-069, left to right: of two glued spans of one kind, the later one takes the braced form. An empty span
        // writes nothing, so nothing glues to it.
        $type = (($node['type'] ?? null) instanceof NodeType ? $node['type'] : null);
        if ($type === NodeType::Text) {
            $c->lineTail = $this->followingLineTail($following);
        }
        if ($followingType === $type && is_array($following) && self::gluesSpan($type, $following)) {
            $after = 0x7B;
        }
        $retry = $type === NodeType::Text && isset(self::PAIRED[$followingType->value ?? ''])
            && str_ends_with(self::str($node, 'value'), '{');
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
     * Whether `$following`, of the same kind as the node before it, is a non-empty span the node glues to.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param array<mixed> $following
     */
    private static function gluesSpan(?NodeType $type, array $following): bool
    {
        return isset(self::PAIRED[$type->value ?? '']) && ($following['children'] ?? []) !== [];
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
        $again = $this->node((array)$nodes[$at - 1], $path . '/' . ($at - 1), $text, 0x7B, $nodes[$at - 2] ?? null);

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
    private static function dotsAhead(array $nodes): array
    {
        $ahead = [];
        $run = 0;
        for ($at = count($nodes) - 1; $at >= 0; $at--) {
            $spelled = self::spelledDots($nodes[$at]);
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
    private static function dotsAfter(mixed $node, int $before): int
    {
        $spelled = self::spelledDots($node);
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
    private static function spelledDots(mixed $node): ?string
    {
        if (!is_array($node)) {
            return null;
        }
        if (($node['type'] ?? null) === NodeType::Text) {
            return self::str($node, 'value');
        }

        return isset($node['attrs']) ? null : self::atom($node);
    }

    /**
     * C2-I-026: a braced comment counts as nothing for its neighbors.
     *
     * @param mixed $node
     *
     * @return bool
     */
    private static function isBracedComment(mixed $node): bool
    {
        return is_array($node) && ($node['type'] ?? null) === NodeType::Comment && ($node['form'] ?? '') === 'braced';
    }

    /**
     * Whether a text node follows the node at `$at` in `$nodes`, past braced comments.
     *
     * @param array<mixed> $nodes
     * @param int $at
     */
    private static function textFollows(array $nodes, int $at): bool
    {
        $k = $at + 1;
        while (self::isBracedComment($nodes[$k] ?? null)) {
            $k++;
        }

        return is_array($nodes[$k] ?? null) && ($nodes[$k]['type'] ?? null) === NodeType::Text;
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
    private static function visibleNext(array $nodes, int $at, Context $c, int $next): int
    {
        $count = count($nodes);
        for ($k = $at + 1; $k < $count; $k++) {
            if (is_array($nodes[$k]) && !self::isBracedComment($nodes[$k])) {
                return self::first($nodes[$k], $c);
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
     *     nodes: array<int, array<mixed>>,
     *     next: int
     * }|null
     */
    private static function siblingFlat(array $nodes, string $path, int $next): ?array
    {
        // Most lists hold no mark, and the keys below are as long as the path.
        $marks = false;
        foreach ($nodes as $node) {
            if (
                is_array($node) && ($node['type'] ?? null) === NodeType::Text && is_string($node['value'] ?? null)
                && strpbrk($node['value'], '/*') !== false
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
            $type = is_array($node) && ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
            if ($type === NodeType::Text) {
                $value = self::str((array)$node, 'value');
                $marks = $marks || strpbrk($value, '/*') !== false;
                $at[$path . '/' . $k] = strlen($flat);
                $flat .= $value;
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $flat .= "\n";
            } else {
                $types[strlen($flat)] = $type;
                $held[strlen($flat)] = is_array($node) ? $node : [];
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
    private static function flatten(array $nodes, string $path, Context $c): void
    {
        foreach ($nodes as $at => $node) {
            $type = is_array($node) && ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
            if ($type === NodeType::Text) {
                $c->flatAt[$path . '/' . $at] = strlen((string)$c->flat);
                $c->flat .= self::str((array)$node, 'value');
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $c->flat .= "\n";
            } else {
                $c->flatTypes[strlen((string)$c->flat)] = $type;
                $offset = strlen((string)$c->flat);
                $c->flatFirst[$offset] = is_array($node) ? self::first($node, $c) : -1;
                $atom = is_array($node) && !isset($node['attrs']) ? self::atom($node) : null;
                if ($atom !== null) {
                    $c->flatAtoms[$offset] = $atom;
                }
                if ($atom === null && is_array($node)) {
                    $c->flatNodes[$offset] = $node;
                }
                $c->flatBraces[$offset] = $atom === null && (!is_array($node) || isset($node['attrs'])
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
    public static function strings(array $node): string
    {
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
    public static function holds(array $node, string $mark, ?string $skip = null): bool
    {
        foreach ($node as $key => $value) {
            if ($key === $skip) {
                continue;
            }
            if (is_string($value) ? str_contains($value, $mark) : is_array($value) && self::holds($value, $mark)) {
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
    public static function openText(array $node, string $mark): string
    {
        $type = ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
        if ($type === NodeType::Text) {
            return self::str($node, 'value') . "\0";
        }
        $name = $type->value ?? '';
        if (in_array($type, self::BARRIERS, true) || (self::BRACED[$name] ?? self::PAIRED[$name] ?? '') === $mark) {
            return '';
        }
        $out = '';
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            $out .= is_array($child) ? self::openText($child, $mark) : '';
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
            if (!is_array($node)) {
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
     * @param array<mixed> $node
     * @param string $mark
     */
    private static function spellsBareMark(array $node, string $mark): bool
    {
        $type = ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
        if ((self::PAIRED[$type->value ?? ''] ?? '') === $mark) {
            return true;
        }
        if (in_array($type, self::BARRIERS, true)) {
            return false;
        }
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (is_array($child) && self::spellsBareMark($child, $mark)) {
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
        for ($span = $nodes[$end] ?? null; is_array($span) && ($span['type'] ?? null) === NodeType::Code; $span = $nodes[$end] ?? null) {
            if ($end > $at) {
                $this->w->lose($path . '/' . $end, NodeType::Code->value, null);
            }
            $value .= self::str($span, 'value');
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
