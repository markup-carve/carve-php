<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * Builds the JavaScript planner's owned leaf units from the spellings recorded by this writer.
 * A source form that cannot be assigned to the tree's marks remains undecided for repair.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class PlanModel
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SPAN_INLINE_FOOTNOTE = [NodeType::Span, NodeType::InlineFootnote];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_EMPHASIS_STRONG = [NodeType::Emphasis, NodeType::Strong];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const CONTAINERS = [
        NodeType::Emphasis, NodeType::Strong, NodeType::Underline, NodeType::Strike, NodeType::Highlight,
        NodeType::Superscript, NodeType::Subscript, NodeType::Insert, NodeType::Delete,
        NodeType::Span, NodeType::InlineFootnote, NodeType::Link, NodeType::InlineExtension,
    ];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    private static function directBraced(NodeRead $read, Node|array $node): bool
    {
        return self::bracedMark($read->kind($node)) !== null && $read->childList($node) !== [];
    }

    /**
     * The mark of a container written as `{x ... x}`.
     */
    private static function bracedMark(?NodeType $type): ?string
    {
        return match ($type) {
            NodeType::Underline => '_',
            NodeType::Strike => '~',
            NodeType::Highlight => '=',
            NodeType::Superscript => '^',
            NodeType::Subscript => ',',
            NodeType::Insert => '+',
            NodeType::Delete => '-',
            default => null,
        };
    }

    /**
     * Inline containers whose marks are determined by the tree, as in `modelInlines()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     */
    public static function directContainer(Node|array $node, NodeRead $read): bool
    {
        $type = $read->kind($node);
        $children = $read->children($node);

        return self::directBraced($read, $node)
            || $type === NodeType::Link
            || ($children !== null && in_array($type, self::KINDS_SPAN_INLINE_FOOTNOTE, true))
            || ($children !== null && $children !== [] && in_array($type, self::KINDS_EMPHASIS_STRONG, true))
            || ($type === NodeType::InlineExtension && $children !== null && self::localExtension($read, $node));
    }

    /**
     * An inline extension named without a namespace, written as `:name[...]`.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    private static function localExtension(NodeRead $read, Node|array $node): bool
    {
        $name = $read->name($node);

        return $name !== null && !str_contains($name, '.');
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<mixed> $nodes
     * @param int $flags
     * @param int $start
     * @param int $end
     * @param string $path
     */
    public static function leaf(
        State $w,
        array $nodes,
        string $path,
        int $end,
        int $start,
        int $flags = 0,
    ): void {
        $plan = $w->plan;
        if ($plan === null || $plan->undecided !== null) {
            return;
        }
        $content = $w->planContents[$path] ?? null;
        $given = $nodes;
        $nodes = $w->read->nodesIn($given);
        if ($content === null || count($nodes) !== count($given)) {
            $plan->undecided = 'model';

            return;
        }
        $place = PlanPlaces::get($plan, $path);
        if (self::coverPlainLeaf($w, $nodes, $path, $end, $flags, $content, $place)) {
            return;
        }
        $leaf = new PlanLeaf($w->read);
        self::inlines($w, $leaf, $nodes, $path, $flags);
        self::finishLeaf($w, $leaf, $nodes, $path, $end, $start, $flags, $content, $place);
    }

    /**
     * @phpstan-param Place|null $place
     *
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param string $content
     * @param array|null $place
     * @param int $flags
     * @param int $end
     * @param string $path
     */
    private static function coverPlainLeaf(
        State $w,
        array $nodes,
        string $path,
        int $end,
        int $flags,
        string $content,
        ?array $place,
    ): bool {
        if (
            $end === Plan::AS_LINE || ($flags & 1) !== 0 || $place === null
            || $place['line'] || $w->abbreviations !== [] || !self::plainLeaf($w->read, $nodes, $content)
        ) {
            return false;
        }
        $plan = $w->plan;
        if ($plan === null) {
            return false;
        }
        $plan->leaves++;
        foreach ($nodes as $at => $node) {
            if ($w->read->is($node, NodeType::Text)) {
                $plan->covered[$path . '/' . $at] = true;
            }
        }

        return true;
    }

    /**
     * @phpstan-param Place|null $place
     *
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param string $content
     * @param array|null $place
     * @param int $flags
     * @param int $start
     * @param int $end
     * @param string $path
     */
    private static function finishLeaf(
        State $w,
        PlanLeaf $leaf,
        array $nodes,
        string $path,
        int $end,
        int $start,
        int $flags,
        string $content,
        ?array $place,
    ): void {
        $plan = $w->plan;
        if ($plan === null) {
            return;
        }
        self::trimLeafEnd($w->read, $leaf, $nodes, $path, $end);
        if ($leaf->undecided === null && $leaf->text() !== $content) {
            $leaf->undecide('model');
        }
        if ($place === null) {
            $leaf->undecide('place');
        }
        $escaped = $leaf->undecided === null ? PlanResolver::analyze(
            $leaf,
            $plan,
            $start,
            $flags,
            $place,
            $w->abbreviations !== [],
            $w->labels !== [],
        ) : [];
        $plan->leaves++;
        self::recordLeaf($plan, $leaf, $escaped);
        array_push($plan->respell, ...$leaf->respell);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param int $end
     * @param string $path
     */
    private static function trimLeafEnd(NodeRead $read, PlanLeaf $leaf, array $nodes, string $path, int $end): void
    {
        if ($end === Plan::AS_CONTENT) {
            $last = $read->kind($nodes[count($nodes) - 1] ?? null);
            if ($last === NodeType::Text) {
                $leaf->trimText(0);
            } elseif (
                $last === NodeType::HardBreak
                && ($leaf->codes[count($leaf->codes) - 1] ?? null) === 10
            ) {
                $leaf->trimLast();
            }
        }
        if ($end === Plan::AS_LINE && count($leaf->codes) > 0) {
            if ($leaf->codes[count($leaf->codes) - 1] !== 10) {
                $leaf->undecide('line end');
            } else {
                $leaf->trimLast();
                $leaf->push(92, PlanLeaf::ATOM, $path, -1);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Plan $plan
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<int, int> $escaped
     */
    private static function recordLeaf(Plan $plan, PlanLeaf $leaf, array $escaped): void
    {
        if ($leaf->undecided !== null) {
            $plan->undecided = $leaf->undecided;
            $before = $leaf->text(max(0, $leaf->where - 16), $leaf->where);
            $after = $leaf->text($leaf->where, min(count($leaf->codes), $leaf->where + 16));
            $plan->detail = json_encode($before) . ' | ' . json_encode($after);
        } else {
            foreach ($leaf->codes as $at => $_) {
                $owner = $leaf->owners[$at];
                if ($leaf->kinds[$at] === PlanLeaf::TEXT && $leaf->ownerIs($at, NodeType::Text)) {
                    $plan->covered[$owner] = true;
                    if (($escaped[$at] ?? 0) !== 0) {
                        $plan->escapes[$owner][$leaf->offsets[$at]] = true;
                    }
                }
            }
            array_push($plan->lost, ...$leaf->lostValues);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param string $content
     */
    private static function plainLeaf(NodeRead $read, array $nodes, string $content): bool
    {
        $offset = 0;
        foreach ($nodes as $index => $node) {
            if ($index % 2 === 1) {
                if (!$read->is($node, NodeType::SoftBreak) || ($content[$offset] ?? '') !== "\n") {
                    return false;
                }
                $offset++;

                continue;
            }
            $value = $read->value($node);
            if (
                !$read->is($node, NodeType::Text)
                || preg_match('/^[A-Za-z0-9]+(?: [A-Za-z0-9]+)*$/D', $value) !== 1
                || substr_compare($content, $value, $offset, strlen($value)) !== 0
            ) {
                return false;
            }
            $offset += strlen($value);
        }

        return count($nodes) % 2 === 1 && $offset === strlen($content);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param int $flags
     * @param string $path
     */
    private static function inlines(State $w, PlanLeaf $leaf, array $nodes, string $path, int $flags): void
    {
        $count = count($nodes);
        for ($at = 0; $at < $count && $leaf->undecided === null; $at++) {
            $node = $nodes[$at] ?? null;
            if ($node === null) {
                continue;
            }
            $nodePath = $path . '/' . $at;
            $part = $w->read->is($node, NodeType::Text) || self::directContainer($node, $w->read)
                ? '' : ($w->planParts[$nodePath] ?? null);
            if ($part === null) {
                $leaf->undecide('model');

                break;
            }
            $from = count($leaf->codes);
            self::node($w, $leaf, $node, $nodePath, $part, $flags);
            if ($w->read->is($node, NodeType::Text) && $w->read->is($nodes[$at + 1] ?? null, NodeType::SoftBreak)) {
                $leaf->trimText($from);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function node(State $w, PlanLeaf $leaf, Node|array $node, string $path, string $part, int $flags): void
    {
        $type = $w->read->kind($node);
        if ($type === NodeType::SmartPunctuation || $type === NodeType::Math) {
            $leaf->nodes[$path] = $node;
        }
        $handled = match ($type) {
            NodeType::Text, NodeType::SoftBreak, NodeType::HardBreak =>
                self::writeTextOrBreak($w, $leaf, $node, $path, $part, $flags, $type),
            NodeType::Underline, NodeType::Strike, NodeType::Highlight, NodeType::Superscript, NodeType::Subscript,
            NodeType::Insert, NodeType::Delete, NodeType::Emphasis, NodeType::Strong =>
                self::writeBracedOrPair($w, $leaf, $node, $path, $part, $flags, $type),
            NodeType::Link => self::writeLink($w, $leaf, $node, $path, $part, $flags, $type),
            NodeType::Span, NodeType::InlineFootnote, NodeType::InlineExtension =>
                self::writeSpanOrExtension($w, $leaf, $node, $path, $part, $flags, $type),
            default => false,
        };
        if ($handled || self::writeGenericContainer($w, $leaf, $node, $path, $part, $flags, $type)) {
            return;
        }
        $leaf->pushString(
            $part,
            PlanLeaf::ATOM,
            $path,
            $type,
            $w->read->form($node),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeTextOrBreak(
        State $w,
        PlanLeaf $leaf,
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        if ($type === NodeType::Text) {
            $value = $w->read->value($node);
            $written = $w->planWrittenEscapes[$path] ?? [];
            $escapes = [];
            foreach ($written as $at => $escaped) {
                if ($escaped) {
                    $escapes[$at] = true;
                }
            }
            $leaf->pushText($value, $path, $escapes);

            return true;
        }
        if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
            $leaf->pushString($part, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeBracedOrPair(
        State $w,
        PlanLeaf $leaf,
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $w->read->children($node);
        $mark = self::bracedMark($type);
        if ($mark !== null && $children !== null && $children !== []) {
            $leaf->pushString('{' . $mark, PlanLeaf::OPEN, $path, $type);
            self::inlines($w, $leaf, $children, $path . '/children', $flags);
            $leaf->pushString($mark . '}', PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $w->read);
            $leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }
        if (($type === NodeType::Emphasis || $type === NodeType::Strong) && $children !== null && $children !== []) {
            $braced = $w->planForms[$path] ?? null;
            if ($braced === null) {
                $leaf->undecide('model');

                return true;
            }
            $mark = $type === NodeType::Emphasis ? '/' : '*';
            $leaf->pushString($braced ? '{' . $mark : $mark, PlanLeaf::OPEN, $path, $type);
            self::inlines($w, $leaf, $children, $path . '/children', $flags | ($type === NodeType::Emphasis ? 2 : 4));
            $leaf->pushString($braced ? $mark . '}' : $mark, PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $w->read);
            $leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeLink(
        State $w,
        PlanLeaf $leaf,
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $w->read->children($node);
        if ($type === NodeType::Link && $children !== null) {
            $raw = $w->planLinkRaw[$path] ?? null;
            $tail = $w->planLinkTail[$path] ?? null;
            if ($raw !== null) {
                $leaf->pushString($raw, PlanLeaf::ATOM, $path, $type);
                self::coverSource($w, $children, $path . '/children');
            } elseif ($tail !== null) {
                if (
                    ($flags & 64) === 0 && self::caretText($w->read, $children[0] ?? null)
                ) {
                    $leaf->undecide('link caret');

                    return true;
                }
                $leaf->pushString('[', PlanLeaf::OPEN, $path, $type);
                self::inlines($w, $leaf, $children, $path . '/children', $flags | 16);
                $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
                $leaf->pushString($tail, PlanLeaf::ATOM, $path, $type);
            } else {
                $leaf->undecide('model');

                return true;
            }
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $w->read);
            $leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeSpanOrExtension(
        State $w,
        PlanLeaf $leaf,
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $w->read->children($node);
        if (($type === NodeType::Span || $type === NodeType::InlineFootnote) && $children !== null) {
            if (
                $type === NodeType::Span && ($flags & 64) === 0 && self::caretText($w->read, $children[0] ?? null)
            ) {
                $leaf->undecide('span caret');

                return true;
            }
            $leaf->pushString($type === NodeType::Span ? '[' : '^[', PlanLeaf::OPEN, $path, $type);
            self::inlines($w, $leaf, $children, $path . '/children', $flags);
            $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $w->read);
            $leaf->pushString($type === NodeType::Span && $block === '' ? '{}' : $block, PlanLeaf::ATOM, $path, $type);

            return true;
        }
        if (
            $type === NodeType::InlineExtension && $children !== null && self::localExtension($w->read, $node)
        ) {
            $leaf->pushString(':' . $w->read->name($node) . '[', PlanLeaf::OPEN, $path, $type);
            self::inlines($w, $leaf, $children, $path . '/children', $flags);
            $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $w->read);
            $leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeGenericContainer(
        State $w,
        PlanLeaf $leaf,
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        ?NodeType $type,
    ): bool {
        $children = $w->read->childList($node);
        if ($type !== null && in_array($type, self::CONTAINERS, true) && $children !== []) {
            $innerPath = $path . '/children';
            $inner = $w->planContents[$innerPath] ?? null;
            $pos = $inner === null ? false : strpos($part, $inner);
            if ($inner !== null && $pos !== false) {
                $open = substr($part, 0, $pos);
                $tail = substr($part, $pos + strlen($inner));
                if ($open !== '' && $tail !== '') {
                    self::emitGenericContainer($w, $leaf, $node, $children, $path, $innerPath, $flags, $type, $open, $tail);

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $children
     * @param string $tail
     * @param string $open
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $innerPath
     * @param string $path
     */
    private static function emitGenericContainer(
        State $w,
        PlanLeaf $leaf,
        Node|array $node,
        array $children,
        string $path,
        string $innerPath,
        int $flags,
        NodeType $type,
        string $open,
        string $tail,
    ): void {
        $leaf->pushString($open, PlanLeaf::OPEN, $path, $type);
        $inside = match ($type) {
            NodeType::Emphasis => 2,
            NodeType::Strong => 4,
            NodeType::Link => 16,
            NodeType::InlineFootnote => 64,
            default => 0,
        };
        self::inlines($w, $leaf, $children, $innerPath, $flags | $inside);
        $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $w->read);
        if ($type === NodeType::Span && $block === '') {
            $block = '{}';
        }
        if ($block !== '' && str_ends_with($tail, $block)) {
            $tail = substr($tail, 0, -strlen($block));
        }
        if ($type === NodeType::Link && str_starts_with($tail, ']')) {
            $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
            $leaf->pushString(substr($tail, 1), PlanLeaf::ATOM, $path, $type);
        } else {
            $leaf->pushString($tail, PlanLeaf::CLOSE, $path, $type);
        }
        if ($block !== '') {
            $leaf->pushString($block, PlanLeaf::ATOM, $path, $type);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param string $path
     */
    private static function coverSource(State $w, array $nodes, string $path): void
    {
        $pending = [[$nodes, $path]];
        while ($pending !== []) {
            [$list, $parent] = array_pop($pending);
            foreach ($list as $at => $node) {
                $here = $parent . '/' . $at;
                if ($w->read->is($node, NodeType::Text) && $w->plan !== null) {
                    $w->plan->covered[$here] = true;
                }
                $children = $w->read->children($node);
                if ($children !== null) {
                    $pending[] = [$children, $here . '/children'];
                }
            }
        }
    }

    /**
     * A text that starts with `^`, which would read back as a footnote opener after `[`.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    private static function caretText(NodeRead $read, Node|array|null $node): bool
    {
        return $read->is($node, NodeType::Text) && str_starts_with($read->value($node), '^');
    }
}
