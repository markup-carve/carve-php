<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @internal
 */
trait CompareRules2
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $bare
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, int}> $open
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, int, array{\MarkupCarve\Carve\Writer\Check\Node, int}|null}> $closers
     */
    private static function pairBrackets(Node $node, Closure $bare, array &$open, array &$closers): void
    {
        $value = $node->value ?? '';
        for ($at = 0, $length = strlen($value); $at < $length; $at++) {
            $ch = $value[$at];
            if (($ch !== Atom::OPEN && $ch !== Atom::CLOSE) || !$bare($node, $at)) {
                continue;
            }
            if ($ch === Atom::OPEN) {
                $open[] = [$node, $at];
            } else {
                $closers[] = [$node, $at, array_pop($open)];
            }
        }
    }

    /**
     * Whether the text before `es[i]` ends in a character that reads on into the markup of `es[i]` (C2-W-125).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private static function joinsNext(array $es, int $i): bool
    {
        $value = $i > 0 ? (self::lastText($es[$i - 1] ?? null)->value ?? '') : '';

        return $value !== '' && str_contains(self::JOINING, $value[strlen($value) - 1]);
    }

    /**
     * The text nodes below `node`; with `$written`, ruby pair text too, which only brackets reach (C2-A-175).
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public static function textsBelow(Node $node, bool $written = false): array
    {
        // One list for the whole subtree: a list per level copies the texts of a deep nest once for each level.
        $texts = [];
        $pending = [$node];
        while (($next = array_pop($pending)) !== null) {
            if ($next->kind === NodeType::Text && $next !== $node) {
                $texts[] = $next;

                continue;
            }
            array_push($pending, ...array_reverse($written ? $next->writtenInlines() : $next->children()));
        }

        return $texts;
    }

    /**
     * C2-W-026, C2-W-092: a line inside the content of `e` that has the shape of a block opener may have opened a
     * block and so ended `e`. The first such line takes the escape of its opener.
     */
    public function escapeContentLine(Node $e): bool
    {
        if (!$e->hasChildren()) {
            return false;
        }
        $nodes = $e->children();
        foreach ($nodes as $at => $node) {
            if ($node->hasChildren() && $this->escapeContentLine($node)) {
                return true;
            }
            $next = $nodes[$at + 1] ?? null;
            if (
                !$node->isBreak() || $next?->kind !== NodeType::Text || !self::hasOpenerShape($nodes, $at + 1)
                || !$this->opensBlockAlone($nodes, $at + 1)
            ) {
                continue;
            }
            if ($this->escapeLeadingOpener(self::leadingTexts($nodes, $at + 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the line that starts at `nodes[from]`, written alone, opens a block: its parse is no single paragraph.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private function opensBlockAlone(array $nodes, int $from): bool
    {
        $end = $from;
        $nodesCount = count($nodes);
        while ($end < $nodesCount && !$nodes[$end]->isBreak()) {
            $end++;
        }
        $line = $this->c->w->spell->inlines($this->c->w, array_slice($nodes, $from, $end - $from), $this->c->flags);
        $known = $this->c->w->shared->lineOpens[$line] ?? null;
        if ($known !== null) {
            return $known;
        }
        $blocks = self::parseChunk($this->c->w, $line)->children();
        $opens = count($blocks) !== 1 || $blocks[0]->kind !== NodeType::Paragraph;
        $this->c->w->shared->lineOpens[$line] = $opens;

        return $opens;
    }

    /**
     * The tree of `$source`, with positions, as mirror nodes (carve-js `parseChunk`). Each call is counted in
     * `parses`, except a repeated short source whose tree the parse cache keeps.
     */
    public static function parseChunk(WriterState $w, string $source): Node
    {
        $plain = $w->plainParse();
        $cacheable = $plain && strlen($source) <= 8192;
        $cache = $w->shared->parseCache;
        $known = $cacheable && array_key_exists($source, $cache->trees);
        if ($known) {
            $cached = $cache->trees[$source];
            if ($cached !== null) {
                return $cached;
            }
        }
        $charge = $w->passMemoState()->noteCharge($source, $cacheable);
        if (!$known) {
            $w->shared->parses++;
            $w->shared->chars += strlen($source);
        }
        // A longer source that one of the last rounds wrote again is counted as a parse, but its tree is reused.
        $recent = $plain && !$cacheable && strlen($source) <= 65536 ? $cache->recentTree($source) : null;
        if ($recent !== null) {
            return $recent;
        }
        $parsed = $w->parsedTree($source, $cacheable);
        if ($cacheable) {
            $cache->remember($source, $parsed, $known);
        } elseif ($plain && strlen($source) <= 65536) {
            $cache->rememberRecent($source, $parsed);
        }
        $w->passMemoState()->keepCharged($charge, $cacheable);

        return $parsed;
    }

    /**
     * The tree `parseChunk` makes for a short source, uncounted, where a replayed pass stands in for that parse.
     */
    public static function sourceTree(WriterState $w, string $source): Node
    {
        return $w->parsedTree($source, true);
    }

    /**
     * How far behind the start of the construct `a` its opener takes the backslash (C2-W-090, C2-W-099).
     */
    public static function openerShift(Node $a): int
    {
        if ($a->kind === NodeType::Image || $a->kind === NodeType::LiteralInline || $a->kind === NodeType::InlineFootnote) {
            return 1;
        }
        if ($a->kind === NodeType::Math) {
            return $a->field('display') === true ? 2 : 1;
        }
        if ($a->kind !== NodeType::SmartPunctuation) {
            return 0;
        }
        $source = $a->string('source') ?? '';

        // The second hyphen, also of the braced en dash `{--}` (C2-I-043).
        return str_starts_with($source, Marks::LBRACE . Atom::HYPHEN) ? Position::BRACED_DASH_OFFSET
            : (str_starts_with($source, Atom::HYPHEN) ? Position::HYPHEN_OFFSET : 0);
    }

    /**
     * The text of `e` holds, at `at`, what the parse read as the construct `a`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param int $at
     * @param int $i
     */
    private function escapeOpener(array $es, int $i, int $at, Node $a): void
    {
        $e = $es[$i];
        $value = $e->value ?? '';
        // C2-I-023: a line comment takes the spaces before it.
        $start = $at + strspn($value, " \t", min($at, strlen($value)));
        if ($a->kind === NodeType::InlineFootnote && $this->escapeEarlyNoteCloser($es, $i, $start)) {
            return;
        }
        // C2-W-099: the shifted character is one of the source run, which may go on in the text nodes behind `e`.
        $holder = $e;
        $shifted = $start + self::openerShift($a);
        for ($k = $i + 1; ($es[$k] ?? null)?->kind === NodeType::Text; $k++) {
            $length = strlen($holder->value ?? '');
            if ($shifted < $length) {
                break;
            }
            $shifted -= $length;
            $holder = $es[$k];
        }
        if ($this->escapeAt($holder, $shifted)) {
            $opener = ($holder->value ?? '')[$shifted] ?? '';
            if (($opener === Atom::OPEN && self::isChainOpener($a)) || ($opener === Atom::TICK && isset(self::SPAN_TYPES[$a->type]))) {
                $this->c->chains[] = [$holder, $shifted, $a];
            }
        } elseif (!$this->escapeAt($e, $start)) {
            $this->c->losses[] = [$e, 'value'];
        }
    }

    /**
     * C2-W-125, case eight: a text `^[` whose span keeps a caret pair of the tree ordinary (C2-I-089) stays bare, and
     * the bare `]` that closed it early takes the backslash. Each round reaches the next such `]` in turn.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $start
     * @param int $i
     */
    private function escapeEarlyNoteCloser(array $es, int $i, int $start): bool
    {
        $value = $es[$i]->value ?? '';
        // The `[` of the opener can start the next text node of a supplied tree.
        $split = $start + 1 === strlen($value);
        $bracket = $split
            ? (($es[$i + 1] ?? null)?->kind === NodeType::Text ? (($es[$i + 1]->value ?? '')[0] ?? '') : '')
            : ($value[$start + 1] ?? '');
        if (($value[$start] ?? '') !== Atom::CARET || $bracket !== Atom::OPEN || !$this->caretPairBehind($es, $i)) {
            return false;
        }
        if (isset($this->c->notesDone[spl_object_id($es[$i])][$start])) {
            return true;
        }
        $closer = $split ? $this->earlyNoteCloser($es, $i + 1, 1) : $this->earlyNoteCloser($es, $i, $start + 2);
        if ($closer === null || !$this->escapeCloserOf($closer)) {
            return false;
        }
        $this->c->earlyCloser = true;
        $this->laterNoteClosers($es, $i, $start + 2);

        return true;
    }

    /**
     * Whether a sibling behind `es[at]` holds a caret pair. Each sibling is walked once, however many openers ask.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $at
     */
    private function caretPairBehind(array $es, int $at): bool
    {
        $count = count($es);
        for ($k = $at + 1; $k < $count; $k++) {
            if ($this->isCaretPair($es[$k])) {
                return true;
            }
        }

        return false;
    }

    private function isCaretPair(Node $node): bool
    {
        return $this->c->caretPairs[spl_object_id($node)] ??= self::holdsCaretPair($this->c->w, $node);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private static function anyCaretPair(WriterState $w, array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (self::holdsCaretPair($w, $node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{\MarkupCarve\Carve\Writer\Check\Node, int} $closer
     */
    private function escapeCloserOf(array $closer): bool
    {
        if (!$this->escapeAt($closer[0], $closer[1])) {
            return false;
        }
        Check::add($this->c->closers, $this->c->last());

        return true;
    }

    /**
     * C2-W-088: each later text `^[` before a caret pair takes its early closer in the same round.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $from
     * @param int $i
     */
    private function laterNoteClosers(array $es, int $i, int $from): void
    {
        $last = count($es) - 1;
        while ($last > $i && !$this->isCaretPair($es[$last])) {
            $last--;
        }
        for ($k = $i; $k < $last; $k++) {
            $text = $es[$k];
            if ($text->kind !== NodeType::Text) {
                continue;
            }
            $value = $text->value ?? '';
            $first = $k === $i ? min($from, strlen($value)) : 0;
            for ($at = strpos($value, Atom::NOTE, $first); $at !== false; $at = strpos($value, Atom::NOTE, $at + 2)) {
                if ($this->isEscaped($text, $at) || $this->isEscaped($text, $at + 1)) {
                    continue;
                }
                $closer = $this->earlyNoteCloser($es, $k, $at + 2);
                if ($closer === null || !$this->escapeCloserOf($closer)) {
                    continue;
                }
                $this->c->notesDone[spl_object_id($text)][$at] = true;
                if ($at + 2 > strlen($value)) {
                    break;
                }
            }
        }
    }

    /**
     * The bare `]` of the text from `es[i]` at `from` on that no bare `[` there pairs with, or null.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $from
     * @param int $i
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\Node, int}|null
     */
    private function earlyNoteCloser(array $es, int $i, int $from): ?array
    {
        $depth = 0;
        // A node of the tree between, as a strong, a code span or a link, holds no bracket of the note.
        $esCount = count($es);
        for ($k = $i; $k < $esCount; $k++) {
            $text = $es[$k];
            $at = $text->kind === NodeType::Text ? $this->unpairedCloser($text, $k === $i ? $from : 0, $depth) : -1;
            if ($at >= 0) {
                return [$text, $at];
            }
        }

        return null;
    }

    private function unpairedCloser(Node $text, int $from, int &$depth): int
    {
        $value = $text->value ?? '';
        for ($at = $from, $length = strlen($value); $at < $length; $at++) {
            $char = $value[$at];
            if (($char !== Atom::OPEN && $char !== Atom::CLOSE) || $this->isEscaped($text, $at)) {
                continue;
            }
            if ($char === Atom::OPEN) {
                $depth++;
            } elseif ($depth-- === 0) {
                return $at;
            }
        }

        return -1;
    }

    /**
     * carve-js `leadingCaret` (write-inline.ts): link or span text that starts with a caret.
     */
    public static function leadingCaret(Node $node): bool
    {
        if ($node->kind !== NodeType::Link && $node->kind !== NodeType::Span) {
            return false;
        }
        $first = $node->children()[0] ?? null;

        return $first?->kind === NodeType::Text && str_starts_with($first->value ?? '', Atom::CARET);
    }

    /**
     * Whether `node` or a node below it is link or span text starting with a caret, which a pending `^[` lets form.
     * One inside an inline footnote opens nothing there (C2-I-089), so it does not count.
     */
    public static function holdsCaretPair(WriterState $w, Node $node): bool
    {
        return (self::leadingCaret($node) && (new PendingNotePair($w, $node))->forms())
            || ($node->kind !== NodeType::InlineFootnote && self::anyCaretPair($w, $node->children()));
    }

    /**
     * Whether the construct `a` forms from a bracket whatever lies between it and its closer (C2-I-076, C2-I-087).
     */
    private static function isChainOpener(Node $a): bool
    {
        if ($a->kind === NodeType::FootnoteRef) {
            return true;
        }
        if (!in_array($a->kind, Position::CHAIN_OPENERS_KINDS, true)) {
            return false;
        }

        return $a->field('key') === null;
    }

    /**
     * Whether the content of `node`, its text or the alternative text of an image, holds `]`.
     */
    private static function holdsCloser(Node $node): bool
    {
        if ($node->kind === NodeType::Image && str_contains($node->string('alt') ?? '', Atom::CLOSE)) {
            return true;
        }
        foreach ($node->children() as $child) {
            if ($child->kind === NodeType::Text ? str_contains($child->value ?? '', Atom::CLOSE) : self::holdsCloser($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The bracket at `at` of the text `node` opened the construct `a`, which `isChainOpener` names. The brackets of
     * its run that form the same construct one per parse are placed in one round (C2-W-088, C2-I-118).
     */
    private function escapeBrackets(Node $node, int $at, Node $a): void
    {
        $value = $node->value ?? '';
        [$start, $end] = self::bracketRun($value, $at);
        // The closer stands in this text: one in a later node, such as a code span, can be taken from it by another construct.
        if (strpos($value, Atom::CLOSE, min($end, strlen($value))) === false) {
            return;
        }
        if ($a->kind === NodeType::FootnoteRef) {
            $this->escapeLabels($node, $at, $end);

            return;
        }
        if (self::holdsCloser($a)) {
            return;
        }
        $sigil = self::sigilOf($value, $at);
        $opens = static fn (int $k): bool => self::sigilOf($value, $k) === $sigil
            && ($sigil === Atom::CARET || ($value[$k + 1] ?? '') !== Atom::CARET);
        for ($k = $at - 1; $k >= $start; $k--) {
            if ($value[$k] !== Atom::OPEN) {
                continue;
            }
            if (!$opens($k)) {
                break;
            }
            $this->escapeAt($node, $k);
        }
        for ($k = $at + 1; $k < $end; $k++) {
            if ($value[$k] !== Atom::OPEN) {
                continue;
            }
            if (!$opens($k)) {
                return;
            }
            $this->escapeAt($node, $k);
        }
    }

    /**
     * The image or footnote sigil glued before the bracket at `at`, or none.
     */
    private static function sigilOf(string $value, int $at): string
    {
        $before = $at > 0 ? $value[$at - 1] : '';

        return $before === Atom::IMAGE || $before === Atom::CARET ? $before : '';
    }

    /**
     * The start and the end of the run of brackets around `at`, each with an image or footnote sigil at most.
     *
     * @return array{int, int}
     */
    private static function bracketRun(string $value, int $at): array
    {
        $inRun = static fn (int $k): bool => ($value[$k] ?? '') === Atom::OPEN
            || ((($value[$k] ?? '') === Atom::IMAGE || ($value[$k] ?? '') === Atom::CARET) && ($value[$k + 1] ?? '') === Atom::OPEN);
        $start = $at;
        while ($start > 0 && $inRun($start - 1)) {
            $start--;
        }
        $end = $at + 1;
        $valueLength = strlen($value);
        while ($end < $valueLength && $inRun($end)) {
            $end++;
        }

        return [$start, $end];
    }

    /**
     * The `[^` behind the footnote reference at `at`, up to the run end `end` (C2-I-079).
     */
    private function escapeLabels(Node $node, int $at, int $end): void
    {
        $value = $node->value ?? '';
        for ($k = $at + 1; $k < $end; $k++) {
            if ($value[$k] !== Atom::OPEN) {
                continue;
            }
            if (($value[$k + 1] ?? '') !== Atom::CARET || $k + 2 >= $end) {
                return;
            }
            $this->escapeAt($node, $k);
        }
    }

    /**
     * C2-W-088: source offsets and the last bare backtick, read once for all chains in a comparison. Offsets are
     * bytes in both engines' terms here, so the map is the identity on the wanted offsets.
     *
     * @param string $source
     * @param list<int> $wanted
     *
     * @return array{array<int, int>, int}
     */
    private static function backtickIndex(string $source, array $wanted): array
    {
        $offsets = [];
        foreach ($wanted as $byte) {
            $offsets[$byte] = min($byte, strlen($source));
        }
        $lastBare = -1;
        $slashes = 0;
        for ($at = 0, $length = strlen($source); $at < $length; $at++) {
            $char = $source[$at];
            if ($char === Atom::TICK && $slashes % 2 === 0) {
                $lastBare = $at;
            }
            $slashes = $char === Atom::ESCAPE ? $slashes + 1 : 0;
        }

        return [$offsets, $lastBare];
    }

    /**
     * C2-W-088: each equal-length run before the last one becomes the next opener when the one before it is escaped.
     */
    private function escapeFollowingRuns(Node $node, int $from, int $width): void
    {
        $value = $node->value ?? '';
        $starts = [];
        for ($start = strpos($value, Atom::TICK, min($from, strlen($value))); $start !== false;) {
            $end = $start + 1;
            while (($value[$end] ?? '') === Atom::TICK) {
                $end++;
            }
            if ($end - $start !== $width) {
                return;
            }
            $starts[] = $start;
            $start = $end >= strlen($value) ? false : strpos($value, Atom::TICK, $end);
        }
        $startsCount = count($starts);
        for ($at = 0; $at + 1 < $startsCount; $at++) {
            $this->escapeAt($node, $starts[$at]);
        }
    }
}
