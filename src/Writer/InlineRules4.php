<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * @internal
 */
trait InlineRules4
{
    /**
     * The kinds `atom()` spells, so a node of any other kind skips its arms.
     *
     * @var array<string, true>
     */
    private const ATOM_KINDS = [
        NodeType::Symbol->value => true,
        NodeType::Tag->value => true,
        NodeType::Mention->value => true,
        NodeType::SnippetUse->value => true,
        NodeType::NonBreakingSpace->value => true,
        NodeType::SmartPunctuation->value => true,
        NodeType::Abbreviation->value => true,
        NodeType::CaptionNumber->value => true,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_MATH = [NodeType::Code, NodeType::Math];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_RAW_INLINE = [NodeType::Code, NodeType::RawInline];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_LITERAL_INLINE_MATH = [NodeType::Code, NodeType::LiteralInline, NodeType::Math];

    /**
     * C2-W-112, C2-W-117, C2-W-124: a backtick run directly behind a code or math span with no attribute block joins its
     * closer. When the span behind opens with as many backticks as that closer, its own closer ends the joined span, so
     * the run goes on through every such span and ends at the first raw span or attribute block. It reads back as one
     * node: a math leader keeps its type and loses its value, a code run that ends in a raw span reads as that raw span,
     * and every other node of the run is lost. Only a table cell, whose pipes keep it from being read back on its own,
     * predicts the run here; other content is read back by `readBack`.
     *
     * @param array<mixed> $nodes
     * @param int $at
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     *
     * @return void
     */
    private function loseGluedRun(array $nodes, int $at, string $path, ?NodeType $type): void
    {
        $node = $nodes[$at] ?? null;
        if (($type !== NodeType::Code && $type !== NodeType::Math) || !is_array($node) || BraceBlock::of($node) !== '') {
            return;
        }
        $spans = $this->writtenSpans($nodes, $at);
        if (count($spans) < 2) {
            return;
        }
        [$leader] = $spans;
        if ($type === NodeType::Code) {
            if (count($leader['nodes']) === 1 || $spans[1]['width'] === $leader['width']) {
                // The leader's code spans are reported by `codeRun`; the raw span behind keeps the joined value.
                $this->w->lose($path . '/' . $at, 'code', null);
            }

            return;
        }
        $this->w->lose($path . '/' . $at, 'math', 'value');
        $width = $leader['width'];
        foreach (array_slice($spans, 1) as $k => $span) {
            if ($k > 0 && $span['width'] !== $width) {
                break;
            }
            foreach ($span['nodes'] as $index => $behind) {
                $this->w->lose($path . '/' . $index, $behind, null);
            }
            if ($span['closed'] || ($k === 0 && $span['width'] !== $width)) {
                break;
            }
            $width = $span['width'];
        }
    }

    /**
     * The spans the writer spells from `$at` on while each opens directly behind the closer before it: consecutive code
     * spans make one span, as `codeRun` writes them. Each has its fence width, its nodes and whether an attribute block
     * or a raw format ends it.
     *
     * @param array<mixed> $nodes
     * @param int $at
     *
     * @return list<array{width: int, nodes: array<int, string>, closed: bool}>
     */
    private function writtenSpans(array $nodes, int $at): array
    {
        $spans = [];
        $end = $at;
        while (is_array($nodes[$end] ?? null)) {
            $type = ($nodes[$end]['type'] ?? null) instanceof NodeType ? $nodes[$end]['type'] : null;
            $allowed = $end === $at ? self::KINDS_CODE_MATH : self::KINDS_CODE_RAW_INLINE;
            if (!in_array($type, $allowed, true)) {
                break;
            }
            $value = '';
            $members = [];
            do {
                $value .= self::str($nodes[$end], 'value');
                $members[$end] = $type->value;
                $closed = $type === NodeType::RawInline || BraceBlock::of($nodes[$end]) !== '';
                $end++;
            } while (
                $type === NodeType::Code && !$closed && is_array($nodes[$end] ?? null)
                && ($nodes[$end]['type'] ?? null) === NodeType::Code
            );
            $spans[] = ['width' => $this->fenceWidth($value), 'nodes' => $members, 'closed' => $closed];
            if ($closed) {
                break;
            }
        }

        return $spans;
    }

    /**
     * The length of the backtick fence `codeSpan` writes around `$value`.
     *
     * @param string $value
     *
     * @return int
     */
    private function fenceWidth(string $value): int
    {
        return strspn($this->w->text->codeSpan($value), '`');
    }

    /**
     * The nominal first character of the written form of `$node`, for the tests of the text before it.
     *
     * @param array<mixed> $node
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return int
     */
    public static function first(array $node, Context $c): int
    {
        $type = (($node['type'] ?? null) instanceof NodeType ? $node['type'] : null);
        if ($type === NodeType::Ruby) {
            return self::firstRuby($node, $c);
        }
        $text = match ($type) {
            NodeType::Text => self::str($node, 'value'),
            NodeType::SmartPunctuation => self::str($node, 'source'),
            NodeType::Abbreviation => self::str($node, 'key'),
            // C2-W-080: below a hard-break opener the break behind written text is the bare line ending; the line
            // start belongs to the node before it.
            NodeType::HardBreak => $c->bareBreaks ? "\n" : '\\',
            NodeType::Comment => self::commentOpener($node),
            default => self::FIRST[$type->value ?? ''] ?? '{',
        };

        return $text === '' ? -1 : Chars::at($text, 0);
    }

    /**
     * The first character a comment writes: its brace, or the space before `//`.
     *
     * @param array<mixed> $node
     */
    private static function commentOpener(array $node): string
    {
        return ($node['form'] ?? '') === 'braced' ? '{' : ' ';
    }

    /**
     * A ruby has no opener in Carve. The text of its first base, or the first annotation parenthesis when that base
     * is empty, is the right neighbor of the node before it.
     *
     * @param array<mixed> $node
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private static function firstRuby(array $node, Context $c): int
    {
        foreach (is_array($node['pairs'] ?? null) ? $node['pairs'] : [] as $pair) {
            foreach (is_array($pair) && is_array($pair['base'] ?? null) ? $pair['base'] : [] as $child) {
                if (is_array($child)) {
                    $first = self::first($child, $c);
                    if ($first >= 0) {
                        return $first;
                    }
                }
            }

            return 0x28;
        }

        return -1;
    }

    /**
     * C2-W-022: before a line break or at the end of the content a backslash and a space are a hard break, so the
     * character itself is written and the node is reported.
     *
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function noBreakSpace(string $path, Context $c, int $next): string
    {
        if ($c->inCell || ($next !== -1 && $next !== 10) || ($c->inLineBlock && $c->beforeHardBreak)) {
            return '\\ ';
        }
        $this->w->lose($path, 'non_breaking_space', null);

        return "\u{00A0}";
    }

    /**
     * The whole spelling of an inline node that is one fixed token, or null.
     *
     * @param array<mixed> $node
     *
     * @return string|null
     */
    private static function atom(array $node): ?string
    {
        $type = $node['type'] ?? null;
        if (!$type instanceof NodeType || !isset(self::ATOM_KINDS[$type->value])) {
            return null;
        }

        return match ($type) {
            NodeType::Symbol => ':' . self::str($node, 'name') . ':',
            NodeType::Tag => '#' . self::str($node, 'name'),
            NodeType::Mention => '@' . self::str($node, 'target'),
            NodeType::SnippetUse => Syntax::spelling(self::str($node, 'name')),
            NodeType::NonBreakingSpace => '\\ ',
            NodeType::SmartPunctuation => self::str($node, 'source'),
            NodeType::Abbreviation => self::str($node, 'key'),
            NodeType::CaptionNumber => '#',
            default => null,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $out
     *
     * @return void
     */
    private function moved(Context $c, string $out): void
    {
        if ($out === '') {
            return;
        }
        $byte = ord($out[-1]);
        $c->last = $byte < 0x80 ? $byte : Chars::before($out, strlen($out));
        $c->lineStart = $c->blockLines && $byte === 10;
        if ($c->lineStart) {
            $c->prevOpenedLine = $c->openedLine;
            $c->openedLine = null;
        }
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param mixed $before
     *
     * @return string
     */
    private function node(array $node, string $path, Context $c, int $next, mixed $before): string
    {
        $type = (($node['type'] ?? null) instanceof NodeType ? $node['type'] : null);
        if ($type === NodeType::Text) {
            if (array_key_exists('dir', $node) || array_key_exists('metadata', $node)) {
                $this->loseTextFields($node, $path);
            }
            $points = $c->inCell ? ($this->w->wrapPoints[$path] ?? null) : null;
            $c->here = $points === null ? $c->flatAt[$path] ?? -1 : -1;
            $c->textPath = $path;
            $out = $points === null ? $this->text($node, $c, $next, $before) : $this->wrapped($node, $points, $c, $next);
            $c->here = -1;
            if ($points === null) {
                $c->runLog[] = new RunEntry($path, $out, $this->textPrefix, $c->escapedAt, $this->textValue, $c->escapeKinds);
            }
            // C2-W-016: a CR at the end of a line is part of the line ending.
            if (str_ends_with($out, "\r")) {
                $this->reportTrailingCr($path, $next, $c->inCell);
            }
            $this->moved($c, $out);

            return $out;
        }

        return $this->ownNode($node, $type, $path, $c, $next, $before);
    }

    /**
     * A node other than text: its own spelling with its attribute block, or its children when it has none.
     *
     * @param array<mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param mixed $before
     */
    private function ownNode(array $node, ?NodeType $type, string $path, Context $c, int $next, mixed $before): string
    {
        $name = $type->value ?? self::str($node, 'type');
        $out = $this->own($node, $type, $path, $c, $next, $before);
        // A traced write reports no losses, and a kind or pair round reported these in the first write of the leaf.
        if (!$this->rewrite && $this->w->repairTrace === null) {
            $this->loseEmptyContent($node, $path, $name);
        }
        if ($out === null) {
            $this->w->lose($path, $name, null);
            $out = $this->children($node, $path, $c, $next, 'fallback');
        } else {
            $out .= $this->attributeBlock($node, $type, $path, $c);
        }
        $this->moved($c, $out);

        return $this->w->repairTrace === null ? $out : $this->tracedNode($out, $path, $name);
    }

    /**
     * C2-W-076: the attribute block glued to a host. C2-I-040: a span takes the block with no part. C2-I-036, C2-W-117:
     * an atom that hosts no attribute block leaves its attributes out.
     *
     * @param array<mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function attributeBlock(array $node, ?NodeType $type, string $path, Context $c): string
    {
        if (isset(self::NO_HOSTS[$type->value ?? ''])) {
            self::loseAtomAttributes($this->w, $node, $path);

            return '';
        }
        if ($type === NodeType::Ruby) {
            return '';
        }
        $block = BraceBlock::of($node, ['pipes' => $c->inCell]);

        return $type === NodeType::Span && $block === '' ? '{}' : $block;
    }

    /**
     * C2-W-117: reports the attributes of an atom in NO_HOSTS, which every path that writes the atom leaves out.
     *
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<mixed> $node
     * @param string $path
     */
    public static function loseAtomAttributes(State $w, array $node, string $path): void
    {
        $field = isset($node['attrs']) ? 'attrs' : (isset($node['lang']) ? 'lang' : (isset($node['dir']) ? 'dir' : null));
        if ($field !== null) {
            $w->lose($path, Kinds::name($node), $field);
        }
    }

    private function reportTrailingCr(string $path, int $next, bool $inCell): void
    {
        // A pipe cell has a closing space and pipe after its last inline unit.
        if ($next === 10 || ($next === -1 && !$inCell)) {
            $this->w->lose($path, 'text', 'value');
        }
    }

    /**
     * C2-W-117: no parse gives an empty text, so content of only empty texts, or ending in a lone one, loses it.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $type
     *
     * @return void
     */
    private function loseEmptyContent(array $node, string $path, string $type): void
    {
        $children = $node['children'] ?? null;
        if (!is_array($children) || $children === []) {
            return;
        }
        $children = array_values($children);
        $lead = $children[0];
        $leadType = is_array($lead) && ($lead['type'] ?? null) instanceof NodeType ? $lead['type'] : null;
        // A first child that writes something of its own leaves the content nonempty (`emptyNested()`).
        if (
            !is_array($lead) || ($leadType === NodeType::Text ? ($lead['value'] ?? '') !== ''
                : !isset(self::PAIRED[$leadType->value ?? '']) && !isset(self::BRACED[$leadType->value ?? '']))
        ) {
            $this->forgetEmptyAt($children, strlen($path));
            $only = false;
        } else {
            $slash = strrpos($path, '/');
            $only = $this->onlyEmptyAt($children, strlen($path), strlen($path) . '/' . substr($path, $slash === false ? 0 : $slash + 1));
        }
        if ($only || self::emptyTextRun($children, count($children) - 1) !== null) {
            $this->w->lose($path, $type, null);
        }
    }

    /**
     * `onlyEmptyText()` with the answer kept by node: the content of a deep nest is written inside out, so each level
     * reads the answer of the level below instead of walking the nest again. A node is keyed by the length of its
     * path and its index, not by the path, which grows with the depth.
     *
     * @param array<mixed> $children
     * @param int $length The length of the node's path.
     * @param string $key
     *
     * @return bool
     */
    private function onlyEmptyAt(array $children, int $length, string $key): bool
    {
        $kept = $this->emptyContent[$key] ?? null;
        // The answer depends on the content alone, and a kept one is read only for an equal content.
        if ($kept !== null && $kept[0] === $children) {
            return $kept[1];
        }
        $nested = self::emptyNested($children);
        $only = $nested !== null;
        if ($only) {
            foreach ($nested as $k => $inner) {
                // The path of a child is the node's path, `/children/` and its index.
                $childLength = $length + 10 + strlen((string)$k);
                if (!is_array($inner) || !$this->onlyEmptyAt($inner, $childLength, $childLength . '/' . $k)) {
                    $only = false;

                    break;
                }
            }
        }
        $this->emptyContent[$key] = [$children, $only];
        $this->forgetEmptyAt($children, $length);

        return $only;
    }

    /**
     * Each answer of `onlyEmptyAt()` is read once, by the level above; a kept one would hold its replaced content alive.
     *
     * @param array<mixed> $children
     * @param int $length The length of the node's path.
     */
    private function forgetEmptyAt(array $children, int $length): void
    {
        if ($this->emptyContent === []) {
            return;
        }
        foreach ($children as $k => $child) {
            $childLength = $length + 10 + strlen((string)$k);
            unset($this->emptyContent[$childLength . '/' . $k]);
        }
    }

    /**
     * The flat test of `onlyEmptyText()`: null where a child writes something of its own, else the content of each
     * child that holds some, by key.
     *
     * @param array<mixed> $children
     *
     * @return array<mixed>|null
     */
    private static function emptyNested(array $children): ?array
    {
        if ($children === []) {
            return null;
        }
        $nested = [];
        foreach ($children as $k => $child) {
            if (!is_array($child)) {
                return null;
            }
            $type = ($child['type'] ?? null) instanceof NodeType ? $child['type'] : null;
            if (
                $type === NodeType::Text ? ($child['value'] ?? '') !== '' : !isset(self::PAIRED[$type->value ?? ''])
                && !isset(self::BRACED[$type->value ?? ''])
            ) {
                return null;
            }
            if (($child['children'] ?? null) !== []) {
                $nested[$k] = $child['children'] ?? null;
            }
        }

        return $nested;
    }

    /**
     * Content that writes nothing: empty texts, and nodes whose own content is empty.
     *
     * @param mixed $children
     * @param \Closure(mixed, int|string): bool|null $inside The test of the content of a child, by its key.
     *
     * @return bool
     */
    private static function onlyEmptyText(mixed $children, ?Closure $inside = null): bool
    {
        if (!is_array($children) || $children === []) {
            return false;
        }
        // The flat test first, so a deep nest is not walked again at every level.
        $nested = [];
        foreach ($children as $k => $child) {
            if (!is_array($child)) {
                return false;
            }
            $type = ($child['type'] ?? null) instanceof NodeType ? $child['type'] : null;
            if ($type === NodeType::Text) {
                if (($child['value'] ?? '') !== '') {
                    return false;
                }

                continue;
            }
            // An empty link or span still writes its brackets.
            if (!isset(self::PAIRED[$type->value ?? '']) && !isset(self::BRACED[$type->value ?? ''])) {
                return false;
            }
            if (($child['children'] ?? null) !== []) {
                $nested[$k] = $child['children'] ?? null;
            }
        }

        return self::allEmpty($nested, $inside);
    }

    /**
     * @param array<mixed> $nested The content of each child that holds some, by the child's key.
     * @param \Closure(mixed, int|string): bool|null $inside
     *
     * @return bool
     */
    private static function allEmpty(array $nested, ?Closure $inside): bool
    {
        $inside ??= static fn (mixed $inner): bool => self::onlyEmptyText($inner);
        foreach ($nested as $k => $inner) {
            if (!$inside($inner, $k)) {
                return false;
            }
        }

        return true;
    }

    private function tracedNode(string $out, string $path, string $type): string
    {
        return $this->w->repairTrace?->inlineNode($out, $path, $type) ?? $out;
    }

    /**
     * C2-L-020: a cell text broken by continuation rows; the joining space before each fragment is the line break.
     *
     * @param array<mixed> $node
     * @param array<int> $points
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function wrapped(array $node, array $points, Context $c, int $next): string
    {
        $value = self::str($node, 'value');
        $out = '';
        $from = 0;
        $at = $c->flatAt[$c->textPath] ?? -1;
        sort($points);
        foreach ($points as $point) {
            if ($point < $from || $point > strlen($value)) {
                continue;
            }
            $piece = substr($value, $from, max(0, $point - 1 - $from));
            $c->here = $at >= 0 ? $at + $from : -1;
            $c->fragmentFrom = $from;
            // C2-W-146: each fragment is a content of its own (C2-B-223) and takes the pair escapes too.
            $out .= $this->w->text->escapePairs($piece, $c, 10) . "\n";
            $c->last = 10;
            $from = $point;
        }
        $c->here = $at >= 0 ? $at + $from : -1;
        $c->fragmentFrom = $from;
        $out .= $this->w->text->escapePairs(substr($value, $from), $c, $next);
        $c->fragmentFrom = 0;

        return $out;
    }

    /**
     * A text node has no carrier for these fields. Check every node, even behind another loss.
     *
     * @param array<string, mixed> $node
     * @param string $path
     */
    private function loseTextFields(array $node, string $path): void
    {
        foreach (['dir', 'metadata'] as $field) {
            if (array_key_exists($field, $node)) {
                $this->w->lose($path, 'text', $field);
            }
        }
    }

    /**
     * C2-I-002: a reader drops the spaces and tabs that start a line. Text of only them is dropped without a report
     * where it also ends the line (C2-W-151), not where more of the line follows it.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     */
    private function reportLeadingValueLoss(string $value, Context $c, int $next): void
    {
        if (
            $c->lineStart && ($c->last === -1 || $c->last === 10) && !$c->inLineBlock && !$c->inCell
            && strspn($value, " \t") > 0 && (trim($value, " \t") !== '' || ($next !== 10 && $next !== -1))
        ) {
            $this->w->lose($c->textPath, 'text', 'value');
        }
    }

    /**
     * C2-I-015, C2-W-125 case six: a text that starts with a backtick right behind a code, literal or math span without
     * attributes would lengthen that span's closing run.
     *
     * @param string $value
     * @param mixed $before
     */
    public static function gluesTick(string $value, mixed $before): bool
    {
        return ($value[0] ?? '') === '`' && is_array($before) && !isset($before['attrs'])
            && in_array($before['type'] ?? null, self::KINDS_CODE_LITERAL_INLINE_MATH, true);
    }
}
