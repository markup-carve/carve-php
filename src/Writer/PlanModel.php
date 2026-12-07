<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * Builds the JavaScript planner's owned leaf units from the spellings recorded by this writer.
 * A source form that cannot be assigned to the tree's marks remains undecided for repair.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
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
     * @var array<string, string>
     */
    private const BRACED = [
        'underline' => '_',
        'strike' => '~',
        'highlight' => '=',
        'superscript' => '^',
        'subscript' => ',',
        'insert' => '+',
        'delete' => '-',
    ];

    /**
     * @param array<mixed> $node
     */
    public static function directBraced(array $node): bool
    {
        $type = $node['type'] ?? null;

        return $type instanceof NodeType && isset(self::BRACED[$type->value])
            && is_array($node['children'] ?? null) && $node['children'] !== [];
    }

    /**
     * Inline containers whose marks are determined by the tree, as in `modelInlines()`.
     *
     * @param array<mixed> $node
     */
    public static function directContainer(array $node): bool
    {
        $type = $node['type'] ?? null;

        return self::directBraced($node)
            || $type === NodeType::Link
            || (is_array($node['children'] ?? null) && in_array($type, self::KINDS_SPAN_INLINE_FOOTNOTE, true))
            || (is_array($node['children'] ?? null) && $node['children'] !== []
                && in_array($type, self::KINDS_EMPHASIS_STRONG, true))
            || ($type === NodeType::InlineExtension && is_array($node['children'] ?? null)
                && is_string($node['name'] ?? null) && !str_contains($node['name'], '.'));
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
        if ($content === null) {
            $plan->undecided = 'model';

            return;
        }
        $place = PlanPlaces::get($plan, $path);
        if (self::coverPlainLeaf($w, $nodes, $path, $end, $flags, $content, $place)) {
            return;
        }
        $leaf = new PlanLeaf();
        self::inlines($w, $leaf, $nodes, $path, $flags);
        self::finishLeaf($w, $leaf, $nodes, $path, $end, $start, $flags, $content, $place);
    }

    /**
     * @phpstan-param Place|null $place
     *
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<mixed> $nodes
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
            || $place['line'] || $w->abbreviations !== [] || !self::plainLeaf($nodes, $content)
        ) {
            return false;
        }
        $plan = $w->plan;
        if ($plan === null) {
            return false;
        }
        $plan->leaves++;
        foreach ($nodes as $at => $node) {
            if (is_array($node) && ($node['type'] ?? null) === NodeType::Text) {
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
     * @param array<mixed> $nodes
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
        self::trimLeafEnd($leaf, $nodes, $path, $end);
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
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<mixed> $nodes
     * @param int $end
     * @param string $path
     */
    private static function trimLeafEnd(PlanLeaf $leaf, array $nodes, string $path, int $end): void
    {
        if ($end === Plan::AS_CONTENT) {
            $last = $nodes[count($nodes) - 1] ?? null;
            if (is_array($last) && ($last['type'] ?? null) === NodeType::Text) {
                $leaf->trimText(0);
            } elseif (
                is_array($last) && ($last['type'] ?? null) === NodeType::HardBreak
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
                if ($leaf->kinds[$at] === PlanLeaf::TEXT && $leaf->ownerTypes[$at] === 'text') {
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
     * @param array<mixed> $nodes
     * @param string $content
     */
    private static function plainLeaf(array $nodes, string $content): bool
    {
        $offset = 0;
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                return false;
            }
            if ($index % 2 === 1) {
                if (($node['type'] ?? null) !== NodeType::SoftBreak || ($content[$offset] ?? '') !== "\n") {
                    return false;
                }
                $offset++;

                continue;
            }
            $value = $node['value'] ?? null;
            if (
                ($node['type'] ?? null) !== NodeType::Text || !is_string($value)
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
     * @param array<mixed> $nodes
     * @param int $flags
     * @param string $path
     */
    private static function inlines(State $w, PlanLeaf $leaf, array $nodes, string $path, int $flags): void
    {
        $count = count($nodes);
        for ($at = 0; $at < $count && $leaf->undecided === null; $at++) {
            $node = $nodes[$at] ?? null;
            if (!is_array($node)) {
                continue;
            }
            $nodePath = $path . '/' . $at;
            $part = ($node['type'] ?? null) === NodeType::Text || self::directContainer($node)
                ? '' : ($w->planParts[$nodePath] ?? null);
            if ($part === null) {
                $leaf->undecide('model');

                break;
            }
            $from = count($leaf->codes);
            self::node($w, $leaf, $node, $nodePath, $part, $flags);
            $following = $nodes[$at + 1] ?? null;
            if (
                ($node['type'] ?? null) === NodeType::Text && is_array($following)
                && ($following['type'] ?? null) === NodeType::SoftBreak
            ) {
                $leaf->trimText($from);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<mixed> $node
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function node(State $w, PlanLeaf $leaf, array $node, string $path, string $part, int $flags): void
    {
        $type = ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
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
            $type->value ?? '',
            is_string($node['form'] ?? null) ? $node['form'] : null,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<string, mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeTextOrBreak(
        State $w,
        PlanLeaf $leaf,
        array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        if ($type === NodeType::Text) {
            $value = is_string($node['value'] ?? null) ? $node['value'] : '';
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
            $leaf->pushString($part, PlanLeaf::ATOM, $path, $type->value);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<string, mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeBracedOrPair(
        State $w,
        PlanLeaf $leaf,
        array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $node['children'] ?? null;
        if (self::directBraced($node) && is_array($children)) {
            $mark = self::BRACED[$type->value] ?? '';
            $leaf->pushString('{' . $mark, PlanLeaf::OPEN, $path, $type->value);
            self::inlines($w, $leaf, $children, $path . '/children', $flags);
            $leaf->pushString($mark . '}', PlanLeaf::CLOSE, $path, $type->value);
            $leaf->pushString(BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0]), PlanLeaf::ATOM, $path, $type->value);

            return true;
        }
        if (($type === NodeType::Emphasis || $type === NodeType::Strong) && is_array($children) && $children !== []) {
            $braced = $w->planForms[$path] ?? null;
            if ($braced === null) {
                $leaf->undecide('model');

                return true;
            }
            $mark = $type === NodeType::Emphasis ? '/' : '*';
            $leaf->pushString($braced ? '{' . $mark : $mark, PlanLeaf::OPEN, $path, $type->value);
            self::inlines($w, $leaf, $children, $path . '/children', $flags | ($type === NodeType::Emphasis ? 2 : 4));
            $leaf->pushString($braced ? $mark . '}' : $mark, PlanLeaf::CLOSE, $path, $type->value);
            $leaf->pushString(BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0]), PlanLeaf::ATOM, $path, $type->value);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<string, mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeLink(
        State $w,
        PlanLeaf $leaf,
        array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $node['children'] ?? null;
        if ($type === NodeType::Link && is_array($children)) {
            $raw = $w->planLinkRaw[$path] ?? null;
            $tail = $w->planLinkTail[$path] ?? null;
            if ($raw !== null) {
                $leaf->pushString($raw, PlanLeaf::ATOM, $path, $type->value);
                self::coverSource($w, $children, $path . '/children');
            } elseif ($tail !== null) {
                $first = $children[0] ?? null;
                if (
                    ($flags & 64) === 0 && is_array($first) && ($first['type'] ?? null) === NodeType::Text
                    && is_string($first['value'] ?? null) && str_starts_with($first['value'], '^')
                ) {
                    $leaf->undecide('link caret');

                    return true;
                }
                $leaf->pushString('[', PlanLeaf::OPEN, $path, $type->value);
                self::inlines($w, $leaf, $children, $path . '/children', $flags | 16);
                $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type->value);
                $leaf->pushString($tail, PlanLeaf::ATOM, $path, $type->value);
            } else {
                $leaf->undecide('model');

                return true;
            }
            $leaf->pushString(BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0]), PlanLeaf::ATOM, $path, $type->value);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<string, mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeSpanOrExtension(
        State $w,
        PlanLeaf $leaf,
        array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $node['children'] ?? null;
        if (($type === NodeType::Span || $type === NodeType::InlineFootnote) && is_array($children)) {
            $first = $children[0] ?? null;
            if (
                $type === NodeType::Span && ($flags & 64) === 0 && is_array($first) && ($first['type'] ?? null) === NodeType::Text
                && is_string($first['value'] ?? null) && str_starts_with($first['value'], '^')
            ) {
                $leaf->undecide('span caret');

                return true;
            }
            $leaf->pushString($type === NodeType::Span ? '[' : '^[', PlanLeaf::OPEN, $path, $type->value);
            self::inlines($w, $leaf, $children, $path . '/children', $flags);
            $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type->value);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0]);
            $leaf->pushString($type === NodeType::Span && $block === '' ? '{}' : $block, PlanLeaf::ATOM, $path, $type->value);

            return true;
        }
        if (
            $type === NodeType::InlineExtension && is_array($children) && is_string($node['name'] ?? null)
            && !str_contains($node['name'], '.')
        ) {
            $leaf->pushString(':' . $node['name'] . '[', PlanLeaf::OPEN, $path, $type->value);
            self::inlines($w, $leaf, $children, $path . '/children', $flags);
            $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type->value);
            $leaf->pushString(BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0]), PlanLeaf::ATOM, $path, $type->value);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<string, mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private static function writeGenericContainer(
        State $w,
        PlanLeaf $leaf,
        array $node,
        string $path,
        string $part,
        int $flags,
        ?NodeType $type,
    ): bool {
        if (
            $type !== null && in_array($type, self::CONTAINERS, true) && is_array($node['children'] ?? null)
            && $node['children'] !== []
        ) {
            $innerPath = $path . '/children';
            $inner = $w->planContents[$innerPath] ?? null;
            $pos = $inner === null ? false : strpos($part, $inner);
            if ($inner !== null && $pos !== false) {
                $open = substr($part, 0, $pos);
                $tail = substr($part, $pos + strlen($inner));
                if ($open !== '' && $tail !== '') {
                    self::emitGenericContainer($w, $leaf, $node, $node['children'], $path, $innerPath, $flags, $type, $open, $tail);

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\PlanLeaf $leaf
     * @param array<string, mixed> $node
     * @param array<mixed> $children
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
        array $node,
        array $children,
        string $path,
        string $innerPath,
        int $flags,
        NodeType $type,
        string $open,
        string $tail,
    ): void {
        $leaf->pushString($open, PlanLeaf::OPEN, $path, $type->value);
        $inside = match ($type) {
            NodeType::Emphasis => 2,
            NodeType::Strong => 4,
            NodeType::Link => 16,
            NodeType::InlineFootnote => 64,
            default => 0,
        };
        self::inlines($w, $leaf, $children, $innerPath, $flags | $inside);
        $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0]);
        if ($type === NodeType::Span && $block === '') {
            $block = '{}';
        }
        if ($block !== '' && str_ends_with($tail, $block)) {
            $tail = substr($tail, 0, -strlen($block));
        }
        if ($type === NodeType::Link && str_starts_with($tail, ']')) {
            $leaf->pushString(']', PlanLeaf::CLOSE, $path, $type->value);
            $leaf->pushString(substr($tail, 1), PlanLeaf::ATOM, $path, $type->value);
        } else {
            $leaf->pushString($tail, PlanLeaf::CLOSE, $path, $type->value);
        }
        if ($block !== '') {
            $leaf->pushString($block, PlanLeaf::ATOM, $path, $type->value);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param array<mixed> $nodes
     * @param string $path
     */
    private static function coverSource(State $w, array $nodes, string $path): void
    {
        $pending = [[$nodes, $path]];
        while ($pending !== []) {
            [$list, $parent] = array_pop($pending);
            foreach ($list as $at => $node) {
                if (!is_array($node)) {
                    continue;
                }
                $here = $parent . '/' . $at;
                if (($node['type'] ?? null) === NodeType::Text && $w->plan !== null) {
                    $w->plan->covered[$here] = true;
                }
                $children = $node['children'] ?? null;
                if (is_array($children)) {
                    $pending[] = [$children, $here . '/children'];
                }
            }
        }
    }
}
