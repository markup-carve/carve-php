<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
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
     * The classes of `ATOM_KINDS`.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, true>
     */
    private const ATOM_CLASSES = [
        Symbol::class => true, Tag::class => true, Mention::class => true,
        SnippetUse::class => true, NonBreakingSpace::class => true,
        SmartPunctuation::class => true, Abbreviation::class => true,
        CaptionNumber::class => true,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_MATH = [NodeType::Code, NodeType::Math];

    /**
     * C2-W-112, C2-W-117, C2-W-124: a backtick run directly behind a code or math span with no attribute block joins its
     * closer. When the span behind opens with as many backticks as that closer, its own closer ends the joined span, so
     * the run goes on through every such span and ends at the first raw span or attribute block. It reads back as one
     * node: a math leader keeps its type and loses its value, a code run that ends in a raw span reads as that raw span,
     * and every other node of the run is lost. Only a table cell, whose pipes keep it from being read back on its own,
     * predicts the run here; other content is read back by `readBack`.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     *
     * @return void
     */
    private function loseGluedRun(array $nodes, int $at, string $path, ?NodeType $type): void
    {
        $node = $nodes[$at] ?? null;
        if (
            ($type !== NodeType::Code && $type !== NodeType::Math)
            || (!$node instanceof Node) || BraceBlock::of($node) !== ''
        ) {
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     *
     * @return list<array{width: int, nodes: array<int, string>, closed: bool}>
     */
    private function writtenSpans(array $nodes, int $at): array
    {
        $spans = [];
        $end = $at;
        while (($nodes[$end] ?? null) instanceof Node) {
            $type = $this->read->kind($nodes[$end]);
            $allowed = $end === $at ? self::KINDS_CODE_MATH : Position::RUN_START_KINDS;
            if (!in_array($type, $allowed, true)) {
                break;
            }
            $value = '';
            $members = [];
            do {
                $value .= $this->read->value($nodes[$end]);
                $members[$end] = $type->value;
                $closed = $type === NodeType::RawInline || BraceBlock::of($nodes[$end]) !== '';
                $end++;
            } while (
                $type === NodeType::Code && !$closed
                && ($nodes[$end] ?? null) instanceof Node
                && $nodes[$end] instanceof Code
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
        return strspn($this->w->text->codeSpan($value), Atom::TICK);
    }

    /**
     * The nominal first character of the written form of `$node`, for the tests of the text before it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return int
     */
    public function first(Node $node, Context $c): int
    {
        $type = Kinds::of($node);
        if ($type === NodeType::Ruby) {
            return $this->firstRuby($node, $c);
        }
        if ($type === NodeType::SmallCaps) {
            return $this->firstSmallCaps($node, $c);
        }
        $text = match ($type) {
            NodeType::Text => $this->read->value($node),
            NodeType::SmartPunctuation => ($this->read->str($node, 'source')),
            NodeType::Abbreviation => ($this->read->str($node, 'key')),
            // C2-W-080: below a hard-break opener the break behind written text is the bare line ending; the line
            // start belongs to the node before it.
            NodeType::HardBreak => $c->bareBreaks ? "\n" : Atom::ESCAPE,
            NodeType::Comment => $this->read->string($node, 'form') === Position::COMMENT_FORM ? '{' : ' ',
            default => self::FIRST[$type->value ?? ''] ?? '{',
        };

        return $text === '' ? -1 : Chars::at($text, 0);
    }

    /**
     * The first character of the node behind `$at`. The reader takes a CR at the line end, and a backslash before it
     * would then stand before the line feed, so such a CR counts as punctuation.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     */
    private function firstBehind(array $nodes, int $at, Context $c, int $next): ?int
    {
        $following = $nodes[$at + 1] ?? null;
        if ($following === null) {
            return null;
        }
        $first = $this->first($following, $c);
        if ($first !== ord("\r") || !$following instanceof Text) {
            return $first;
        }
        $behind = ltrim(substr($following->value, 1), " \t");
        $beyond = $nodes[$at + 2] ?? null;
        $endsLine = $behind === '' ? $beyond instanceof SoftBreak || ($beyond === null && $next < 0) : $behind[0] === "\n";

        return $endsLine ? ord(Marks::LBRACE) : $first;
    }

    /**
     * A ruby has no opener in Carve. The text of its first base, or the first annotation parenthesis when that base
     * is empty, is the right neighbor of the node before it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function firstRuby(Node $node, Context $c): int
    {
        foreach ($this->read->nodes($node, 'pairs') ?? [] as $pair) {
            foreach ($this->read->nodes($pair, 'base') ?? [] as $child) {
                $first = $this->first($child, $c);
                if ($first >= 0) {
                    return $first;
                }
            }

            return 0x28;
        }

        return -1;
    }

    /**
     * C2-A-175: the writer writes only the content of small caps, so that content is the right neighbor (C2-W-097).
     */
    private function firstSmallCaps(Node $node, Context $c): int
    {
        foreach ($this->read->childList($node) as $child) {
            $first = $this->first($child, $c);
            if ($first >= 0) {
                return $first === ord("\r") ? ord(Marks::LBRACE) : $first;
            }
        }

        return ord(Marks::LBRACE);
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
        if ($this->spellsNoBreakSpace($c, $next, $c->beforeHardBreak)) {
            return '\\ ';
        }
        $this->w->lose($path, 'non_breaking_space', null);

        return "\u{00A0}";
    }

    private function spellsNoBreakSpace(Context $c, int $next, bool $beforeHardBreak): bool
    {
        return $c->inCell || ($next !== -1 && $next !== 10) || ($c->inLineBlock && $beforeHardBreak);
    }

    /**
     * The whole spelling of an inline node that is one fixed token, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string|null
     */
    private function atom(Node $node): ?string
    {
        if (!isset(self::ATOM_CLASSES[$node::class])) {
            return null;
        }
        $type = $this->read->kind($node);
        if (!$type instanceof NodeType || !isset(self::ATOM_KINDS[$type->value])) {
            return null;
        }

        return match ($type) {
            NodeType::Symbol => Atom::COLON . ($this->read->str($node, 'name')) . Atom::SYMBOL_END,
            NodeType::Tag => Atom::TAG . ($this->read->str($node, 'name')),
            NodeType::Mention => Atom::MENTION . ($this->read->str($node, 'target')),
            NodeType::SnippetUse => Syntax::spelling($this->read->str($node, 'name')),
            NodeType::NonBreakingSpace => '\\ ',
            NodeType::SmartPunctuation => ($this->read->str($node, 'source')),
            NodeType::Abbreviation => ($this->read->str($node, 'key')),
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function node(array $nodes, int $at, string $path, Context $c, int $next): string
    {
        $node = $nodes[$at];
        $before = $nodes[$at - 1] ?? null;
        $type = $this->read->kind($node);
        if ($type === NodeType::Text) {
            if ($this->read->has($node, 'metadata')) {
                $this->w->lose($path, 'text', 'metadata');
            }
            $points = $c->inCell ? ($this->w->wrapPoints[$path] ?? null) : null;
            $c->here = $points === null ? $c->flatAt[$path] ?? -1 : -1;
            $c->textPath = $path;
            $out = $points === null ? $this->text($nodes, $at, $c, $next) : $this->wrapped($nodes, $at, $points, $c, $next);
            $c->here = -1;
            if ($points === null) {
                $c->runLog[] = new RunEntry($path, $out, $this->textPrefix, $c->escapedAt, $this->textValue, $c->escapeKinds);
            }
            // C2-W-016: a CR at the end of a line is part of the line ending.
            if (str_ends_with($out, "\r") && BraceBlock::of($node) === '') {
                $out = $this->trailingCr($out, $path, $next, $c, $before);
            }
            $this->moved($c, $out);

            return $out;
        }

        $name = Kinds::name($node);
        $out = $this->own($node, $type, $path, $c, $next, $before);
        // A traced write reports no losses, and a kind or pair round reported these in the first write of the leaf.
        if (!$this->rewrite && $this->w->repairTrace === null) {
            $this->loseEmptyContent($node, $path, $name);
        }
        if ($out === null) {
            $this->w->lose($path, $name, null);
            $out = $this->lostContent($node, $path, $c, $next);
        } else {
            $out .= $this->attributeBlock($node, $type, $path, $c);
        }
        $this->moved($c, $out);

        return $this->w->repairTrace === null ? $out : $this->tracedNode($out, $path, $name);
    }

    /**
     * C2-A-175, C2-X-028: the content of a node with no spelling. The report of an extension covers its attributes.
     */
    private function lostContent(Node $node, string $path, Context $c, int $next): string
    {
        $this->lastVisible = null;
        $content = $this->children($node, $path, $c, $next, 'fallback');
        $this->replaced = $node;

        return $content;
    }

    /**
     * C2-W-076: the attribute block glued to a host. C2-I-040: a span takes the block with no part. C2-I-036, C2-W-117:
     * an atom that hosts no attribute block leaves its attributes out.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function attributeBlock(Node $node, ?NodeType $type, string $path, Context $c): string
    {
        if (isset(self::NO_HOSTS[$type->value ?? ''])) {
            $this->loseAtomAttributes($this->w, $node, $path);

            return '';
        }
        // C2-W-117: the attributes of a pair that is left out would be read at the node before it.
        if ($type === NodeType::Ruby || $this->read->isOmittedPair($node)) {
            return '';
        }
        $block = BraceBlock::of($node, ['pipes' => $c->inCell]);

        return $type === NodeType::Span && $block === '' ? '{}' : $block;
    }

    /**
     * C2-W-117: reports the attributes of an atom in NO_HOSTS, which every path that writes the atom leaves out.
     *
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     */
    public function loseAtomAttributes(State $w, Node $node, string $path): void
    {
        $field = null;
        foreach (['attrs', 'lang', 'dir'] as $name) {
            if ($this->read->has($node, $name)) {
                $field = $name;

                break;
            }
        }
        if ($field !== null) {
            $w->lose($path, Kinds::name($node), $field);
        }
    }

    private function trailingCr(string $out, string $path, int $next, Context $c, ?Node $before): string
    {
        // A pipe cell writes a space for a line break, and one before its closing pipe.
        if (!$c->inCell && ($next === 10 || $next === -1)) {
            $this->w->lose($path, 'text', 'value');
            if ($out === "\r" && $before instanceof NonBreakingSpace) {
                return '';
            }
        }

        return $out;
    }

    /**
     * C2-W-117: no parse gives an empty text, so content of only empty texts, or ending in a lone one, loses it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $type
     *
     * @return void
     */
    private function loseEmptyContent(Node $node, string $path, string $type): void
    {
        $children = array_values($this->read->childList($node));
        if ($children === []) {
            return;
        }
        $lead = $children[0];
        $leadType = $this->read->kind($lead);
        // A first child that writes something of its own leaves the content nonempty (`emptyNested()`).
        if (
            ($leadType === NodeType::Text ? $this->read->value($lead) !== ''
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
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
        $nested = $this->emptyNested($children);
        $only = $nested !== null;
        if ($only) {
            foreach ($nested as $k => $inner) {
                // The path of a child is the node's path, `/children/` and its index.
                $childLength = $length + 10 + strlen((string)$k);
                if ($inner === null || !$this->onlyEmptyAt($inner, $childLength, $childLength . '/' . $k)) {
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return array<array-key, array<int, \MarkupCarve\Carve\Ast\Node>|null>|null A child without children holds null.
     */
    private function emptyNested(array $children): ?array
    {
        if ($children === []) {
            return null;
        }
        $nested = [];
        foreach ($children as $k => $child) {
            $type = $this->read->kind($child);
            if (
                $type === NodeType::Text ? $this->read->value($child) !== '' : !isset(self::PAIRED[$type->value ?? ''])
                && !isset(self::BRACED[$type->value ?? ''])
            ) {
                return null;
            }
            $grand = $this->read->children($child);
            if ($grand !== []) {
                $nested[$k] = $grand;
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
            if ($child instanceof Text) {
                if ($child->value !== '') {
                    return false;
                }

                continue;
            }
            if (!$child instanceof Node) {
                return false;
            }
            $type = $child->type();
            // An empty link or span still writes its brackets.
            if (!isset(self::PAIRED[$type->value ?? '']) && !isset(self::BRACED[$type->value ?? ''])) {
                return false;
            }
            $grand = is_array($child->children ?? null) ? $child->children : null;
            if ($grand !== []) {
                $nested[$k] = $grand;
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $index
     * @param array<int> $points
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function wrapped(array $nodes, int $index, array $points, Context $c, int $next): string
    {
        $value = $this->read->value($nodes[$index]);
        $before = $nodes[$index - 1] ?? null;
        $out = '';
        $from = 0;
        $at = $c->flatAt[$c->textPath] ?? -1;
        $boundary = $before === null ? null : $this->read->pairBoundary($before)[1];
        sort($points);
        foreach ($points as $point) {
            if ($point < $from || $point > strlen($value)) {
                continue;
            }
            $piece = substr($value, $from, max(0, $point - 1 - $from));
            $c->here = $at >= 0 ? $at + $from : -1;
            $c->fragmentFrom = $from;
            // C2-W-146: each fragment is a content of its own (C2-B-223) and takes the pair escapes too.
            $out .= $this->w->text->escapePairs($piece, $c, 10, $boundary) . "\n";
            $boundary = null;
            $c->last = 10;
            $from = $point;
        }
        $c->here = $at >= 0 ? $at + $from : -1;
        $c->fragmentFrom = $from;
        $c->extensionNext = $this->extensionBehindColon($nodes, $index);
        $out .= $this->w->text->escapePairs(substr($value, $from), $c, $next, $boundary);
        $c->extensionNext = null;
        $c->fragmentFrom = 0;

        return $out;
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
        return ($value[0] ?? '') === Atom::TICK && $before instanceof Node && !isset($before->attrs)
            && in_array($before->type(), Position::RUN_END_KINDS, true);
    }
}
