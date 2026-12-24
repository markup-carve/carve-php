<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @internal
 */
trait CompareRules1
{
    /**
     * Whether the children of `$node` are inlines (carve-js `isInlineParent`).
     */
    public static function isInlineParent(Node $node): bool
    {
        return isset(self::INLINE_PARENTS[$node->type]);
    }

    /**
     * @param list<mixed> $a
     * @param mixed $b
     */
    private static function sameList(array $a, mixed $b): bool
    {
        if (!is_array($b) || !array_is_list($b) || count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $at => $item) {
            if (!self::sameValue($item, $b[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $left
     * @param array<mixed> $right
     */
    private static function sameFields(array $left, array $right): bool
    {
        foreach ($left as $name => $value) {
            if (!self::skipped($left, (string)$name, false) && $value !== null && !self::sameValue($value, $right[$name] ?? null)) {
                return false;
            }
        }
        foreach ($right as $name => $value) {
            if (!self::skipped($right, (string)$name, false) && $value !== null && !isset($left[$name])) {
                return false;
            }
        }

        return true;
    }

    private static function sameValue(mixed $a, mixed $b): bool
    {
        if (is_array($a) && array_is_list($a)) {
            return self::sameList($a, $b);
        }

        return is_array($a) && is_array($b) && !array_is_list($b) ? self::sameFields($a, $b) : $a === $b;
    }

    /**
     * C2-A-162: only typed nodes have geometry and the generated resolution results.
     *
     * @param array<mixed> $node
     * @param bool $spanMarks
     * @param string $name
     */
    private static function skipped(array $node, string $name, bool $spanMarks): bool
    {
        $type = $node['type'] ?? null;
        $type = $type instanceof NodeType ? $type->value : $type;
        if (!is_string($type) || !isset(Tables::AST_RESULTS[$type])) {
            return false;
        }
        if ($name === 'pos' || $name === 'segments' || $name === 'srcByteLength') {
            return true;
        }
        $when = Tables::AST_RESULTS[$type][$name] ?? null;
        if ($when === null) {
            return false;
        }
        if ($when === 'reference use') {
            return isset($node['key']);
        }
        if ($when === 'derived from authored span mark') {
            return $spanMarks;
        }

        return true;
    }

    private function isCompared(Node $node, string $name): bool
    {
        // C2-A-162: `skipped` reads the position from the carve-js result table, where the PHP tree packs it in `pos`.
        if ($name === 'pos' || in_array($name, self::NODE_SLOTS, true)) {
            return false;
        }
        $data = $node->field('data');
        if ($name === 'data' && is_array($data) && array_diff_key($data, self::IGNORED_DATA) === []) {
            return false;
        }
        if ($name === 'title') {
            return !$node->hasSlot('title');
        }

        return !self::skipped($node->fieldMap() + ['type' => $node->type], $name, $this->c->spanMarks);
    }

    /**
     * C2-W-136, C2-W-050: the `attrs` of `e` as the parse holds them: without the keys the writer reported and did not
     * write, and with each value in the spelling the writer gave it.
     */
    private function writtenAttrs(Node $e): mixed
    {
        $keys = $this->c->w->lostKeys[spl_object_id($e)] ?? null;
        $attrs = $e->field('attrs');
        if (!is_array($attrs)) {
            return $attrs;
        }
        $pairs = is_array($attrs['keyValues'] ?? null) ? $attrs['keyValues'] : [];
        if ($keys === null && !self::hasRespelledValue($pairs)) {
            return $attrs;
        }
        $keyValues = self::writtenKeyValues($pairs, $keys);
        $rest = $attrs;
        unset($rest['keyValues']);
        if ($keyValues !== []) {
            $rest['keyValues'] = $keyValues;
        }
        $classes = is_array($attrs['classes'] ?? null) ? $attrs['classes'] : [];

        return !isset($rest['id']) && $classes === [] && $keyValues === [] ? null : $rest;
    }

    /**
     * @param array<mixed> $pairs
     */
    private static function hasRespelledValue(array $pairs): bool
    {
        foreach ($pairs as $pair) {
            if (is_array($pair) && is_string($pair[1] ?? null) && str_contains($pair[1], "\n")) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $pairs
     * @param list<string>|null $keys
     *
     * @return list<array{string, string}>
     */
    private static function writtenKeyValues(array $pairs, ?array $keys): array
    {
        $keyValues = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !is_string($pair[0] ?? null) || !is_string($pair[1] ?? null)) {
                continue;
            }
            if ($keys === null || !in_array($pair[0], $keys, true)) {
                $keyValues[] = [$pair[0], self::spelledValue($pair[1])];
            }
        }

        return $keyValues;
    }

    /**
     * carve-js `spelledValue` (write-attributes.ts): a line feed of a value is written as a space.
     */
    private static function spelledValue(string $value): string
    {
        return str_replace("\n", ' ', $value);
    }

    /**
     * The name of the first field in which `e` and `a` differ, or null.
     */
    public function differingField(Node $e, Node $a): ?string
    {
        // Columns are a field of the table even when both lists are nonempty node slots.
        if ($e->kind === NodeType::Table && count($e->slot('columns') ?? []) !== count($a->slot('columns') ?? [])) {
            return 'columns';
        }
        foreach ($e->fieldMap() as $name => $field) {
            $name = (string)$name;
            $value = $name === 'attrs' ? $this->writtenAttrs($e) : $field;
            if ($value !== null && $this->isCompared($e, $name) && !self::sameValue($value, $a->field($name))) {
                return $name;
            }
        }
        foreach ($a->fieldMap() as $name => $value) {
            $name = (string)$name;
            if ($value !== null && !isset($e->fieldMap()[$name]) && $this->isCompared($a, $name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Asks for the other spelling of `node`.
     */
    public function changeForm(Node $node): void
    {
        $this->c->forms[] = $node;
        $this->c->respelled[spl_object_id($node)] = $node;
    }

    public function mark(Node $node, int $at, bool $escaped): void
    {
        $this->c->marks[spl_object_id($node)][$at] = $escaped;
    }

    public function isEscaped(Node $node, int $at): bool
    {
        $asked = $this->c->marks[spl_object_id($node)][$at] ?? null;
        if ($asked !== null) {
            return $asked;
        }

        return $this->c->w->hasEscape($node, $at);
    }

    /**
     * Asks for a backslash before the character `at` of the text node. False where that character takes none.
     */
    public function escapeAt(Node $node, int $at): bool
    {
        if (!$this->takesEscape($node, $at)) {
            return false;
        }
        $this->c->escapes[] = new Escape($node, $at);
        $this->mark($node, $at, true);

        return true;
    }

    /**
     * Whether the character `at` of the text node can take a backslash and has none.
     */
    public function takesEscape(Node $node, int $at): bool
    {
        $value = $node->value ?? '';
        if ($at < 0 || $at >= strlen($value) || !self::isAsciiPunctuation($value[$at]) || $this->isEscaped($node, $at)) {
            return false;
        }

        // C2-A-175: text written for a lost node takes only the escapes of the bracket it stands in.
        return !isset($this->c->w->shared->lostContent[spl_object_id($node)]) || $value[$at] === Atom::OPEN || $value[$at] === Atom::CLOSE;
    }

    /**
     * Asks for a backslash before the last brace of the stream and records the stream for the rounds behind it.
     */
    public function escapeStream(BraceStream $stream): bool
    {
        $brace = $stream->last($this);
        if ($brace === null || !$this->escapeAt($brace->node, $brace->at)) {
            return false;
        }
        $stream->asked = $this->c->last();
        $this->c->braceStreams[spl_object_id($stream->asked)] = $stream;

        return true;
    }

    public static function isAsciiPunctuation(string $char): bool
    {
        return $char !== '' && strlen($char) === 1 && ctype_punct($char);
    }

    /**
     * The offsets at which a line that reads as a block opener can be made text, best first (C2-W-092).
     * C2-W-099: of a hyphen run the second hyphen. An ordered marker is escaped at its delimiter,
     * since a backslash before a digit or a letter is no escape (C2-I-012).
     *
     * @return list<int>
     */
    public static function openerOffsets(string $value): array
    {
        $offsets = [];
        if (str_starts_with($value, Tables::SMART_SOURCES['en_dash'])) {
            $offsets[] = Position::HYPHEN_OFFSET;
        }
        $offsets[] = 0;
        $end = strspn($value, Position::ORDERED_PREFIX);
        if ($end > 0 && isset(Shape::ORDERED[$value[$end] ?? ''])) {
            $offsets[] = $end;
        }

        return $offsets;
    }

    /**
     * The text nodes from `nodes[from]` up to the first other node: the opener of a line may span them (C2-W-092).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function leadingTexts(array $nodes, int $from): array
    {
        $texts = [];
        for ($at = $from; ($nodes[$at] ?? null)?->kind === NodeType::Text; $at++) {
            $texts[] = $nodes[$at];
        }

        return $texts;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     */
    private static function joinedValue(array $texts): string
    {
        return implode('', array_map(static fn (Node $text): string => $text->value ?? '', $texts));
    }

    /**
     * C2-B-130, C2-W-090: the spaces that lead a line of a line block are content, so its opener is escaped at its
     * first mark behind them.
     *
     * @return list<int>
     */
    private static function lineOpenerOffsets(string $value): array
    {
        $lead = strspn($value, ' ');

        return $lead > 0 && $lead < strlen($value) ? [$lead] : [];
    }

    /**
     * Escapes the opener of the text that `texts` hold joined, at the character it falls on in whichever node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     * @param bool $inLine
     */
    private function escapeLeadingOpener(array $texts, bool $inLine = false): bool
    {
        if ($texts === []) {
            return false;
        }
        $value = self::joinedValue($texts);
        $offsets = $inLine ? [...self::openerOffsets($value), ...self::lineOpenerOffsets($value)] : self::openerOffsets($value);
        foreach ($offsets as $offset) {
            $k = 0;
            $last = count($texts) - 1;
            while ($k < $last) {
                $length = strlen($texts[$k]->value ?? '');
                if ($offset < $length) {
                    break;
                }
                $offset -= $length;
                $k++;
            }
            if (!$this->escapeAt($texts[$k], $offset)) {
                continue;
            }
            // C2-W-088: the line kind is read from the first text of the line; a run split over nodes gives no kind.
            if ($k === 0) {
                $this->c->lineEscapes[spl_object_id($texts[$k])][$offset] = true;
            } else {
                $this->c->ownEscapes[spl_object_id($texts[$k])][$offset] = true;
            }

            return true;
        }

        return false;
    }

    /**
     * The line that starts at `nodes[from]` opened a block: escapes its opener (C2-W-090, C2-W-092).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $from
     */
    public function escapeLineStart(array $nodes, int $from, Node $owner): void
    {
        $this->c->misaligned = true;
        if ($this->escapeLeadingLineMarkup($nodes, $from, $owner)) {
            return;
        }
        $first = $nodes[$from] ?? null;
        if ($this->c->stageB && $first !== null && $this->escapeNestedLineStart($first)) {
            return;
        }
        $nodesCount = count($nodes);
        for ($at = $from + 1; $at < $nodesCount && !$nodes[$at]->isBreak(); $at++) {
            if ($nodes[$at]->kind === NodeType::Text && $this->escapeAt($nodes[$at], 0)) {
                return;
            }
        }
        // The markup of the first node of the line reads as a block opener: its other spelling may not (C2-W-005).
        if ($first !== null && $this->hasOtherForm($first)) {
            $this->changeForm($first);
        } else {
            $this->c->losses[] = [$first ?? $owner, null];
        }
    }

    /**
     * Escapes a block opener at the leading text or attribute lines of this tree line.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $from
     */
    private function escapeLeadingLineMarkup(array $nodes, int $from, Node $owner): bool
    {
        if ($this->escapeAttributeLinesAbove($nodes, $from, $owner)) {
            return true;
        }
        if (!$this->escapeLeadingOpener(self::leadingTexts($nodes, $from), $owner->kind === NodeType::Line)) {
            return false;
        }
        // C2-W-088: a line opener of the paragraph reports its line kind on every line. A line that starts inside an
        // inline node takes its own escape; a later brace line is left to the brace repairs (CC-3339).
        if ($this->c->stageB && $owner->kind === NodeType::Paragraph && $nodes === $owner->children() && $this->c->escapes !== []) {
            $last = $this->c->last();
            if ($from === 0 || (($last->node->value ?? '')[$last->at] ?? '') !== Marks::LBRACE) {
                Check::add($this->c->constructs, $last);
            }
        }

        return true;
    }

    /**
     * A block opener can start in the first text inside an inline node on the line.
     */
    private function escapeNestedLineStart(Node $root): bool
    {
        $node = $root;
        while ($node->kind !== NodeType::Text) {
            $first = $node->children()[0] ?? null;
            if ($first === null) {
                return false;
            }
            $node = $first;
        }
        if ($node === $root) {
            return $this->escapeLeadingOpener([$node]);
        }
        $id = spl_object_id($node);
        // Comparison and opener lines both report the line: the backslash of the first report already repairs it.
        if (isset($this->c->ownEscapes[$id])) {
            return true;
        }
        if (!$this->escapeLeadingOpener([$node])) {
            return false;
        }
        // C2-W-088: a construct on the opener of a tree node is that node, so its repair gives no kind.
        $this->c->ownEscapes[$id] = $this->c->lineEscapes[$id];

        return true;
    }

    /**
     * C2-I-028: where every line of the block above `nodes[from]` is a whole attribute block, they read as attribute
     * lines and the line at `from` starts a block of its own; the first brace takes the backslash (C2-W-125 case one).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $from
     */
    private function escapeAttributeLinesAbove(array $nodes, int $from, Node $owner): bool
    {
        $first = $nodes[0] ?? null;
        if (
            $first?->kind !== NodeType::Text || $from === 0 || !($nodes[$from - 1] ?? null)?->isBreak()
            || ($owner->children()[0] ?? null) !== $first
        ) {
            return false;
        }
        $line = '';
        for ($at = 0; $at < $from; $at++) {
            $node = $nodes[$at];
            if ($node->isBreak()) {
                $text = rtrim($line, " \t");
                if (($text[0] ?? '') !== Marks::LBRACE || !self::isAttributeBlock($text)) {
                    return false;
                }
                $line = '';
            } elseif ($node->kind === NodeType::Text) {
                $line .= $node->value ?? '';
            } else {
                return false;
            }
        }

        return $this->escapeAt($first, 0);
    }

    /**
     * Whether `$text` is one whole attribute block (carve-js `readAttributeBlock(text, 0, length) === length`).
     */
    private static function isAttributeBlock(string $text): bool
    {
        return AttributeParser::read($text, 0, strlen($text), new Attrs()) === strlen($text);
    }

    public function hasOtherForm(Node $node): bool
    {
        if ($this->c->w->form($node) > 0 || isset($this->c->respelled[spl_object_id($node)])) {
            return false;
        }
        // C2-W-069: a pair braced for its content or place has no bare form; asking for one would only restart the rounds.
        if ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong) {
            return !$this->c->w->isBracedAnyway($node);
        }
        if ($node->kind === NodeType::Comment) {
            return true;
        }

        return $this->c->w->recordedRaw($node) !== null;
    }

    /**
     * The last text node below `node`, or `node` itself where it is one.
     */
    public static function lastText(?Node $node): ?Node
    {
        for ($at = $node;;) {
            if ($at === null) {
                return null;
            }
            if ($at->kind === NodeType::Text) {
                return $at;
            }
            $children = $at->children();
            $at = $children === [] ? null : $children[count($children) - 1];
        }
    }

    /**
     * Whether `value` holds, from `at` on, spaces or tabs and then a CR.
     */
    private static function endsLineWithCr(string $value, int $at): bool
    {
        $k = $at + strspn($value, " \t", $at);

        return ($value[$k] ?? '') === "\r";
    }

    /**
     * Asks for a backslash in `text` where its end reads on into the markup behind it: before a last character that
     * joins that markup, or else before its last opening brace, which may open a brace form that takes the markup
     * (C2-I-043).
     */
    public function escapeEnd(?Node $text, bool $braces, ?string $behind = null): bool
    {
        if ($text === null) {
            return false;
        }
        $value = $text->value ?? '';
        $last = $value === '' ? '' : $value[strlen($value) - 1];
        if (
            $last !== '' && str_contains(self::JOINING, $last) && ($behind === null || self::joins($last, $behind))
            && $this->escapeAt($text, strlen($value) - 1)
        ) {
            return true;
        }
        $brace = strrpos($value, Marks::LBRACE);

        return $braces && $brace !== false && $this->escapeAt($text, $brace);
    }

    /**
     * Whether the character `last` reads on into the markup `behind`.
     */
    private static function joins(string $last, string $behind): bool
    {
        if ($last === Atom::ESCAPE || $last === Atom::TICK) {
            return $behind !== '';
        }

        return $last === Atom::MATH ? str_starts_with($behind, Atom::TICK) : str_starts_with($behind, Atom::OPEN);
    }

    /**
     * Asks for a backslash before the first bare closing mark of `e` in its content, or before the first bracket in it.
     * C2-W-125, case five: of brackets, each bare `]` that closes no bare `[` of the content ends `e` early in turn.
     */
    public function escapeInContent(Node $e): bool
    {
        $mark = self::CLOSING_MARKS[$e->type] ?? null;
        if ($mark === null || !$e->hasChildren()) {
            return false;
        }
        if (
            $mark === Atom::CLOSE
            && ($this->escapeLoneClosers($e) || (!$this->readsBracketConstruct($e) && $this->escapeUnclosedBrackets($e)))
        ) {
            return true;
        }

        return $this->escapeCloser($e->children(), 0, 0, $mark)
            || ($mark === Atom::CLOSE && $this->escapeMark($e->children(), 0, 0, Atom::OPEN));
    }

    private function escapeLoneClosers(Node $e): bool
    {
        $c = $this->c;
        $asked = false;
        $open = [];
        $inner = null;
        $bare = static fn (Node $node, int $at): bool => !$c->compare()->isEscaped($node, $at);
        $closers = self::contentClosers($e->children(), $bare, $inner, $open);
        foreach ($closers as [$text, $at, $partner]) {
            if ($partner === null) {
                $asked = $this->escapeAt($text, $at) || $asked;
            }
        }

        return $asked;
    }

    /**
     * The bare `]` in `nodes`, the content of a bracketed node, each with the bare `[` of that content it closes, or
     * null. A bracketed node inside has its own content: it is skipped, or pushed to `inner` where that is given.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $bare
     * @param list<\MarkupCarve\Carve\Writer\Check\Node>|null $inner
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, int}> $open
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\Node, int, array{\MarkupCarve\Carve\Writer\Check\Node, int}|null}>
     */
    public static function contentClosers(array $nodes, Closure $bare, ?array &$inner, array &$open): array
    {
        $closers = [];
        $pending = array_reverse($nodes);
        while (($node = array_pop($pending)) !== null) {
            if (isset(self::BRACKETED[$node->type])) {
                if ($inner !== null) {
                    $inner[] = $node;
                }
            } elseif ($node->kind === NodeType::Text) {
                self::pairBrackets($node, $bare, $open, $closers);
            } else {
                $children = $node->writtenInlines();
                for ($at = count($children) - 1; $at >= 0; $at--) {
                    $pending[] = $children[$at];
                }
            }
        }

        return $closers;
    }
}
