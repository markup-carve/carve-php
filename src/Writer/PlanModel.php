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

    private function __construct(private readonly State $w, private readonly PlanLeaf $leaf)
    {
    }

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
        $model = new self($w, new PlanLeaf($w->read));
        $model->inlines($nodes, $path, $flags);
        $model->finishLeaf($nodes, $path, $end, $start, $flags, $content, $place);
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param string $content
     * @param array|null $place
     * @param int $flags
     * @param int $start
     * @param int $end
     * @param string $path
     */
    private function finishLeaf(
        array $nodes,
        string $path,
        int $end,
        int $start,
        int $flags,
        string $content,
        ?array $place,
    ): void {
        $plan = $this->w->plan;
        if ($plan === null) {
            return;
        }
        $this->trimLeafEnd($this->w->read, $nodes, $path, $end);
        if ($this->leaf->undecided === null && $this->leaf->text() !== $content) {
            $this->leaf->undecide('model');
        }
        if ($place === null) {
            $this->leaf->undecide('place');
        }
        $escaped = $this->leaf->undecided === null ? PlanResolver::analyze(
            $this->leaf,
            $plan,
            $start,
            $flags,
            $place,
            $this->w->abbreviations !== [],
            $this->w->labels !== [],
        ) : [];
        $plan->leaves++;
        $this->recordLeaf($plan, $escaped);
        array_push($plan->respell, ...$this->leaf->respell);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param int $end
     * @param string $path
     */
    private function trimLeafEnd(NodeRead $read, array $nodes, string $path, int $end): void
    {
        if ($end === Plan::AS_CONTENT) {
            $last = $read->kind($nodes[count($nodes) - 1] ?? null);
            if ($last === NodeType::Text) {
                $this->leaf->trimText(0);
            } elseif (
                $last === NodeType::HardBreak
                && ($this->leaf->codes[count($this->leaf->codes) - 1] ?? null) === 10
            ) {
                $this->leaf->trimLast();
            }
        }
        if ($end === Plan::AS_LINE && count($this->leaf->codes) > 0) {
            if ($this->leaf->codes[count($this->leaf->codes) - 1] !== 10) {
                $this->leaf->undecide('line end');
            } else {
                $this->leaf->trimLast();
                $this->leaf->push(92, PlanLeaf::ATOM, $path, -1);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Plan $plan
     * @param array<int, int> $escaped
     */
    private function recordLeaf(Plan $plan, array $escaped): void
    {
        if ($this->leaf->undecided !== null) {
            $plan->undecided = $this->leaf->undecided;
            $before = $this->leaf->text(max(0, $this->leaf->where - 16), $this->leaf->where);
            $after = $this->leaf->text($this->leaf->where, min(count($this->leaf->codes), $this->leaf->where + 16));
            $plan->detail = json_encode($before) . ' | ' . json_encode($after);
        } else {
            foreach ($this->leaf->codes as $at => $_) {
                $owner = $this->leaf->owners[$at];
                if ($this->leaf->kinds[$at] === PlanLeaf::TEXT && $this->leaf->ownerIs($at, NodeType::Text)) {
                    $plan->covered[$owner] = true;
                    if (($escaped[$at] ?? 0) !== 0) {
                        $plan->escapes[$owner][$this->leaf->offsets[$at]] = true;
                    }
                }
            }
            array_push($plan->lost, ...$this->leaf->lostValues);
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param int $flags
     * @param string $path
     */
    private function inlines(array $nodes, string $path, int $flags): void
    {
        $count = count($nodes);
        for ($at = 0; $at < $count && $this->leaf->undecided === null; $at++) {
            $node = $nodes[$at] ?? null;
            if ($node === null) {
                continue;
            }
            $nodePath = $path . '/' . $at;
            $part = $this->w->read->is($node, NodeType::Text) || self::directContainer($node, $this->w->read)
                ? '' : ($this->w->planParts[$nodePath] ?? null);
            if ($part === null) {
                $this->leaf->undecide('model');

                break;
            }
            $from = count($this->leaf->codes);
            $this->node($node, $nodePath, $part, $flags);
            if ($this->w->read->is($node, NodeType::Text) && $this->w->read->is($nodes[$at + 1] ?? null, NodeType::SoftBreak)) {
                $this->leaf->trimText($from);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private function node(Node|array $node, string $path, string $part, int $flags): void
    {
        $type = $this->w->read->kind($node);
        if ($type === NodeType::SmartPunctuation || $type === NodeType::Math) {
            $this->leaf->nodes[$path] = $node;
        }
        $handled = match ($type) {
            NodeType::Text, NodeType::SoftBreak, NodeType::HardBreak =>
                $this->writeTextOrBreak($node, $path, $part, $flags, $type),
            NodeType::Underline, NodeType::Strike, NodeType::Highlight, NodeType::Superscript, NodeType::Subscript,
            NodeType::Insert, NodeType::Delete, NodeType::Emphasis, NodeType::Strong =>
                $this->writeBracedOrPair($node, $path, $part, $flags, $type),
            NodeType::Link => $this->writeLink($node, $path, $part, $flags, $type),
            NodeType::Span, NodeType::InlineFootnote, NodeType::InlineExtension =>
                $this->writeSpanOrExtension($node, $path, $part, $flags, $type),
            default => false,
        };
        if ($handled || $this->writeGenericContainer($node, $path, $part, $flags, $type)) {
            return;
        }
        $this->leaf->pushString(
            $part,
            PlanLeaf::ATOM,
            $path,
            $type,
            $this->w->read->form($node),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private function writeTextOrBreak(
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        if ($type === NodeType::Text) {
            $value = $this->w->read->value($node);
            $written = $this->w->planWrittenEscapes[$path] ?? [];
            $escapes = [];
            foreach ($written as $at => $escaped) {
                if ($escaped) {
                    $escapes[$at] = true;
                }
            }
            $this->leaf->pushText($value, $path, $escapes);

            return true;
        }
        if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
            $this->leaf->pushString($part, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private function writeBracedOrPair(
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $this->w->read->children($node);
        $mark = self::bracedMark($type);
        if ($mark !== null && $children !== null && $children !== []) {
            $this->leaf->pushString('{' . $mark, PlanLeaf::OPEN, $path, $type);
            $this->inlines($children, $path . '/children', $flags);
            $this->leaf->pushString($mark . '}', PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $this->w->read);
            $this->leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }
        if (($type === NodeType::Emphasis || $type === NodeType::Strong) && $children !== null && $children !== []) {
            $braced = $this->w->planForms[$path] ?? null;
            if ($braced === null) {
                $this->leaf->undecide('model');

                return true;
            }
            $mark = $type === NodeType::Emphasis ? '/' : '*';
            $this->leaf->pushString($braced ? '{' . $mark : $mark, PlanLeaf::OPEN, $path, $type);
            $this->inlines($children, $path . '/children', $flags | ($type === NodeType::Emphasis ? 2 : 4));
            $this->leaf->pushString($braced ? $mark . '}' : $mark, PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $this->w->read);
            $this->leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private function writeLink(
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $this->w->read->children($node);
        if ($type === NodeType::Link && $children !== null) {
            $raw = $this->w->planLinkRaw[$path] ?? null;
            $tail = $this->w->planLinkTail[$path] ?? null;
            if ($raw !== null) {
                $this->leaf->pushString($raw, PlanLeaf::ATOM, $path, $type);
                $this->coverSource($children, $path . '/children');
            } elseif ($tail !== null) {
                if (
                    ($flags & 64) === 0 && self::caretText($this->w->read, $children[0] ?? null)
                ) {
                    $this->leaf->undecide('link caret');

                    return true;
                }
                $this->leaf->pushString('[', PlanLeaf::OPEN, $path, $type);
                $this->inlines($children, $path . '/children', $flags | 16);
                $this->leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
                $this->leaf->pushString($tail, PlanLeaf::ATOM, $path, $type);
            } else {
                $this->leaf->undecide('model');

                return true;
            }
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $this->w->read);
            $this->leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private function writeSpanOrExtension(
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        NodeType $type,
    ): bool {
        $children = $this->w->read->children($node);
        if (($type === NodeType::Span || $type === NodeType::InlineFootnote) && $children !== null) {
            if (
                $type === NodeType::Span && ($flags & 64) === 0 && self::caretText($this->w->read, $children[0] ?? null)
            ) {
                $this->leaf->undecide('span caret');

                return true;
            }
            $this->leaf->pushString($type === NodeType::Span ? '[' : '^[', PlanLeaf::OPEN, $path, $type);
            $this->inlines($children, $path . '/children', $flags);
            $this->leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $this->w->read);
            $this->leaf->pushString($type === NodeType::Span && $block === '' ? '{}' : $block, PlanLeaf::ATOM, $path, $type);

            return true;
        }
        if (
            $type === NodeType::InlineExtension && $children !== null && self::localExtension($this->w->read, $node)
        ) {
            $this->leaf->pushString(':' . $this->w->read->name($node) . '[', PlanLeaf::OPEN, $path, $type);
            $this->inlines($children, $path . '/children', $flags);
            $this->leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
            $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $this->w->read);
            $this->leaf->pushString($block, PlanLeaf::ATOM, $path, $type);

            return true;
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param int $flags
     * @param string $part
     * @param string $path
     */
    private function writeGenericContainer(
        Node|array $node,
        string $path,
        string $part,
        int $flags,
        ?NodeType $type,
    ): bool {
        $children = $this->w->read->childList($node);
        if ($type !== null && in_array($type, self::CONTAINERS, true) && $children !== []) {
            $innerPath = $path . '/children';
            $inner = $this->w->planContents[$innerPath] ?? null;
            $pos = $inner === null ? false : strpos($part, $inner);
            if ($inner !== null && $pos !== false) {
                $open = substr($part, 0, $pos);
                $tail = substr($part, $pos + strlen($inner));
                if ($open !== '' && $tail !== '') {
                    $this->emitGenericContainer($node, $children, $path, $innerPath, $flags, $type, $open, $tail);

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $children
     * @param string $tail
     * @param string $open
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $flags
     * @param string $innerPath
     * @param string $path
     */
    private function emitGenericContainer(
        Node|array $node,
        array $children,
        string $path,
        string $innerPath,
        int $flags,
        NodeType $type,
        string $open,
        string $tail,
    ): void {
        $this->leaf->pushString($open, PlanLeaf::OPEN, $path, $type);
        $inside = match ($type) {
            NodeType::Emphasis => 2,
            NodeType::Strong => 4,
            NodeType::Link => 16,
            NodeType::InlineFootnote => 64,
            default => 0,
        };
        $this->inlines($children, $innerPath, $flags | $inside);
        $block = BraceBlock::of($node, ['pipes' => ($flags & 1) !== 0], $this->w->read);
        if ($type === NodeType::Span && $block === '') {
            $block = '{}';
        }
        if ($block !== '' && str_ends_with($tail, $block)) {
            $tail = substr($tail, 0, -strlen($block));
        }
        if ($type === NodeType::Link && str_starts_with($tail, ']')) {
            $this->leaf->pushString(']', PlanLeaf::CLOSE, $path, $type);
            $this->leaf->pushString(substr($tail, 1), PlanLeaf::ATOM, $path, $type);
        } else {
            $this->leaf->pushString($tail, PlanLeaf::CLOSE, $path, $type);
        }
        if ($block !== '') {
            $this->leaf->pushString($block, PlanLeaf::ATOM, $path, $type);
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param string $path
     */
    private function coverSource(array $nodes, string $path): void
    {
        $pending = [[$nodes, $path]];
        while ($pending !== []) {
            [$list, $parent] = array_pop($pending);
            foreach ($list as $at => $node) {
                $here = $parent . '/' . $at;
                if ($this->w->read->is($node, NodeType::Text) && $this->w->plan !== null) {
                    $this->w->plan->covered[$here] = true;
                }
                $children = $this->w->read->children($node);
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
