<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;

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
            if (($ch !== '[' && $ch !== ']') || !$bare($node, $at)) {
                continue;
            }
            if ($ch === '[') {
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
        $texts = [];
        foreach ($written ? $node->writtenInlines() : $node->children() as $child) {
            array_push($texts, ...($child->type === 'text' ? [$child] : self::textsBelow($child, $written)));
        }

        return $texts;
    }

    /**
     * C2-W-026, C2-W-092: a line inside the content of `e` that has the shape of a block opener may have opened a
     * block and so ended `e`. The first such line takes the escape of its opener.
     */
    public static function escapeContentLine(Check $c, Node $e): bool
    {
        if (!$e->hasChildren()) {
            return false;
        }
        $nodes = $e->children();
        foreach ($nodes as $at => $node) {
            if ($node->hasChildren() && self::escapeContentLine($c, $node)) {
                return true;
            }
            $next = $nodes[$at + 1] ?? null;
            if (
                !$node->isBreak() || $next?->type !== 'text' || !self::hasOpenerShape($nodes, $at + 1)
                || !self::opensBlockAlone($c, $nodes, $at + 1)
            ) {
                continue;
            }
            if (self::escapeLeadingOpener($c, self::leadingTexts($nodes, $at + 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the line that starts at `nodes[from]`, written alone, opens a block: its parse is no single paragraph.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private static function opensBlockAlone(Check $c, array $nodes, int $from): bool
    {
        $end = $from;
        $nodesCount = count($nodes);
        while ($end < $nodesCount && !$nodes[$end]->isBreak()) {
            $end++;
        }
        $line = $c->w->spell->inlines($c->w, array_slice($nodes, $from, $end - $from), $c->flags);
        $known = $c->w->shared->lineOpens[$line] ?? null;
        if ($known !== null) {
            return $known;
        }
        $blocks = self::parseChunk($c->w, $line)->children();
        $opens = count($blocks) !== 1 || $blocks[0]->type !== 'paragraph';
        $c->w->shared->lineOpens[$line] = $opens;

        return $opens;
    }

    /**
     * The tree of `$source`, with positions, as mirror nodes (carve-js `parseChunk`). Each call is counted in
     * `parses`, except a repeated short source whose tree the parse cache keeps.
     */
    public static function parseChunk(WriterState $w, string $source): Node
    {
        $plain = self::plainParse($w);
        $cacheable = $plain && strlen($source) <= 8192;
        $cache = $w->shared->parseCache;
        $known = $cacheable && array_key_exists($source, $cache->trees);
        if ($known) {
            $cached = $cache->trees[$source];
            if ($cached !== null) {
                return $cached;
            }
        }
        $charge = PassMemo::noteCharge($w, $source, $cacheable);
        if (!$known) {
            $w->shared->parses++;
            $w->shared->chars += strlen($source);
        }
        // A longer source that one of the last rounds wrote again is counted as a parse, but its tree is reused.
        $recent = $plain && !$cacheable && strlen($source) <= 65536 ? $cache->recentTree($source) : null;
        if ($recent !== null) {
            return $recent;
        }
        $parsed = self::parsedTree($w, $source, $cacheable);
        if ($cacheable) {
            $cache->remember($source, $parsed, $known);
        } elseif ($plain && strlen($source) <= 65536) {
            $cache->rememberRecent($source, $parsed);
        }
        PassMemo::keepCharged($w, $charge, $cacheable);

        return $parsed;
    }

    /**
     * Whether a parse of the writer reads nothing but its source, so a tree of the same source can stand in for it.
     */
    private static function plainParse(WriterState $w): bool
    {
        return ($w->options['extensions'] ?? []) === [] && $w->abbreviations === [] && $w->linkKeys === [];
    }

    /**
     * The tree `parseChunk` makes for a short source, uncounted, where a replayed pass stands in for that parse.
     */
    public static function sourceTree(WriterState $w, string $source): Node
    {
        return self::parsedTree($w, $source, true);
    }

    /**
     * A source whose tree the parse cache gave up is counted as `parseChunk` counts it, but its tree is reused.
     */
    private static function parsedTree(WriterState $w, string $source, bool $cacheable): Node
    {
        $store = $w->shared->parseCache->kept;
        $short = $cacheable && strlen($source) <= KeptTrees::MAX_PARSED_SOURCE;
        if ($short && isset($store->parsed[$source])) {
            return $store->parsed[$source];
        }
        // A group is read with the link keys and abbreviations of its document in place of its own (carve-js `parsedTree`).
        $options = $w->options + ['scope' => $w->foldedScope ?? ['linkKeys' => $w->linkKeys, 'abbreviations' => $w->abbreviations]];
        $read = $w->compare->read($source, $options);
        $parsed = strlen($source) > 65536 ? Node::mirrorConsumed($read) : Node::mirror($read, '', false, true);
        $parsed->place($source);
        if ($short) {
            $store->keep($source, $parsed);
        }

        return $parsed;
    }

    /**
     * How far behind the start of the construct `a` its opener takes the backslash (C2-W-090, C2-W-099).
     */
    private static function openerShift(Node $a): int
    {
        if ($a->type === 'image' || $a->type === 'literal_inline' || $a->type === 'inline_footnote') {
            return 1;
        }
        if ($a->type === 'math') {
            return $a->field('display') === true ? 2 : 1;
        }
        if ($a->type !== 'smart_punctuation') {
            return 0;
        }
        $source = $a->string('source') ?? '';

        // The second hyphen, also of the braced en dash `{--}` (C2-I-043).
        return str_starts_with($source, '{-') ? 2 : (str_starts_with($source, '-') ? 1 : 0);
    }

    /**
     * The text of `e` holds, at `at`, what the parse read as the construct `a`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param int $at
     * @param int $i
     */
    private static function escapeOpener(Check $c, array $es, int $i, int $at, Node $a): void
    {
        $e = $es[$i];
        $value = $e->value ?? '';
        // C2-I-023: a line comment takes the spaces before it.
        $start = $at + strspn($value, " \t", min($at, strlen($value)));
        if ($a->type === 'inline_footnote' && self::escapeEarlyNoteCloser($c, $es, $i, $start)) {
            return;
        }
        // C2-W-099: the shifted character is one of the source run, which may go on in the text nodes behind `e`.
        $holder = $e;
        $shifted = $start + self::openerShift($a);
        for ($k = $i + 1; ($es[$k] ?? null)?->type === 'text'; $k++) {
            $length = strlen($holder->value ?? '');
            if ($shifted < $length) {
                break;
            }
            $shifted -= $length;
            $holder = $es[$k];
        }
        if (self::escapeAt($c, $holder, $shifted)) {
            $opener = ($holder->value ?? '')[$shifted] ?? '';
            if (($opener === '[' && self::isChainOpener($a)) || ($opener === '`' && isset(self::SPAN_TYPES[$a->type]))) {
                $c->chains[] = [$holder, $shifted, $a];
            }
        } elseif (!self::escapeAt($c, $e, $start)) {
            $c->losses[] = [$e, 'value'];
        }
    }

    /**
     * C2-W-125, case eight: a text `^[` whose span keeps a caret pair of the tree ordinary (C2-I-089) stays bare, and
     * the bare `]` that closed it early takes the backslash. Each round reaches the next such `]` in turn.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $start
     * @param int $i
     */
    private static function escapeEarlyNoteCloser(Check $c, array $es, int $i, int $start): bool
    {
        $value = $es[$i]->value ?? '';
        // The `[` of the opener can start the next text node of a supplied tree.
        $split = $start + 1 === strlen($value);
        $bracket = $split
            ? (($es[$i + 1] ?? null)?->type === 'text' ? (($es[$i + 1]->value ?? '')[0] ?? '') : '')
            : ($value[$start + 1] ?? '');
        if (($value[$start] ?? '') !== '^' || $bracket !== '[' || !self::anyCaretPair(array_slice($es, $i + 1))) {
            return false;
        }
        if (isset($c->notesDone[spl_object_id($es[$i])][$start])) {
            return true;
        }
        $closer = $split ? self::earlyNoteCloser($c, $es, $i + 1, 1) : self::earlyNoteCloser($c, $es, $i, $start + 2);
        if ($closer === null || !self::escapeCloserOf($c, $closer)) {
            return false;
        }
        $c->earlyCloser = true;
        self::laterNoteClosers($c, $es, $i, $start + 2);

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private static function anyCaretPair(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (self::holdsCaretPair($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param array{\MarkupCarve\Carve\Writer\Check\Node, int} $closer
     */
    private static function escapeCloserOf(Check $c, array $closer): bool
    {
        if (!self::escapeAt($c, $closer[0], $closer[1])) {
            return false;
        }
        Check::add($c->closers, $c->last());

        return true;
    }

    /**
     * C2-W-088: each later text `^[` before a caret pair takes its early closer in the same round.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $from
     * @param int $i
     */
    private static function laterNoteClosers(Check $c, array $es, int $i, int $from): void
    {
        $esCount = count($es);
        for ($k = $i; $k < $esCount; $k++) {
            $text = $es[$k];
            if ($text->type !== 'text' || !self::anyCaretPair(array_slice($es, $k + 1))) {
                continue;
            }
            $value = $text->value ?? '';
            $first = $k === $i ? min($from, strlen($value)) : 0;
            for ($at = strpos($value, '^[', $first); $at !== false; $at = strpos($value, '^[', $at + 2)) {
                if (self::isEscaped($c, $text, $at) || self::isEscaped($c, $text, $at + 1)) {
                    continue;
                }
                $closer = self::earlyNoteCloser($c, $es, $k, $at + 2);
                if ($closer === null || !self::escapeCloserOf($c, $closer)) {
                    continue;
                }
                $c->notesDone[spl_object_id($text)][$at] = true;
                if ($at + 2 > strlen($value)) {
                    break;
                }
            }
        }
    }

    /**
     * The bare `]` of the text from `es[i]` at `from` on that no bare `[` there pairs with, or null.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $from
     * @param int $i
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\Node, int}|null
     */
    private static function earlyNoteCloser(Check $c, array $es, int $i, int $from): ?array
    {
        $depth = 0;
        // A node of the tree between, as a strong, a code span or a link, holds no bracket of the note.
        $esCount = count($es);
        for ($k = $i; $k < $esCount; $k++) {
            $text = $es[$k];
            $at = $text->type === 'text' ? self::unpairedCloser($c, $text, $k === $i ? $from : 0, $depth) : -1;
            if ($at >= 0) {
                return [$text, $at];
            }
        }

        return null;
    }

    private static function unpairedCloser(Check $c, Node $text, int $from, int &$depth): int
    {
        $value = $text->value ?? '';
        for ($at = $from, $length = strlen($value); $at < $length; $at++) {
            $char = $value[$at];
            if (($char !== '[' && $char !== ']') || self::isEscaped($c, $text, $at)) {
                continue;
            }
            if ($char === '[') {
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
        if ($node->type !== 'link' && $node->type !== 'span') {
            return false;
        }
        $first = $node->children()[0] ?? null;

        return $first?->type === 'text' && str_starts_with($first->value ?? '', '^');
    }

    /**
     * Whether `node` or a node below it is link or span text starting with a caret, the bracket of which forms `[^`.
     * One inside an inline footnote opens nothing there (C2-I-089), so it does not count.
     */
    public static function holdsCaretPair(Node $node): bool
    {
        return self::leadingCaret($node) || ($node->type !== 'inline_footnote' && self::anyCaretPair($node->children()));
    }

    /**
     * Whether the construct `a` forms from a bracket whatever lies between it and its closer (C2-I-076, C2-I-087).
     */
    private static function isChainOpener(Node $a): bool
    {
        if ($a->type === 'footnote_ref') {
            return true;
        }
        if (!in_array($a->type, ['link', 'image', 'span', 'inline_footnote'], true)) {
            return false;
        }

        return $a->field('key') === null;
    }

    /**
     * Whether the content of `node`, its text or the alternative text of an image, holds `]`.
     */
    private static function holdsCloser(Node $node): bool
    {
        if ($node->type === 'image' && str_contains($node->string('alt') ?? '', ']')) {
            return true;
        }
        foreach ($node->children() as $child) {
            if ($child->type === 'text' ? str_contains($child->value ?? '', ']') : self::holdsCloser($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The bracket at `at` of the text `node` opened the construct `a`, which `isChainOpener` names. The brackets of
     * its run that form the same construct one per parse are placed in one round (C2-W-088, C2-I-118).
     */
    private static function escapeBrackets(Check $c, Node $node, int $at, Node $a): void
    {
        $value = $node->value ?? '';
        [$start, $end] = self::bracketRun($value, $at);
        // The closer stands in this text: one in a later node, such as a code span, can be taken from it by another construct.
        if (strpos($value, ']', min($end, strlen($value))) === false) {
            return;
        }
        if ($a->type === 'footnote_ref') {
            self::escapeLabels($c, $node, $at, $end);

            return;
        }
        if (self::holdsCloser($a)) {
            return;
        }
        $sigil = self::sigilOf($value, $at);
        $opens = static fn (int $k): bool => self::sigilOf($value, $k) === $sigil && ($sigil === '^' || ($value[$k + 1] ?? '') !== '^');
        for ($k = $at - 1; $k >= $start; $k--) {
            if ($value[$k] !== '[') {
                continue;
            }
            if (!$opens($k)) {
                break;
            }
            self::escapeAt($c, $node, $k);
        }
        for ($k = $at + 1; $k < $end; $k++) {
            if ($value[$k] !== '[') {
                continue;
            }
            if (!$opens($k)) {
                return;
            }
            self::escapeAt($c, $node, $k);
        }
    }

    /**
     * The image or footnote sigil glued before the bracket at `at`, or none.
     */
    private static function sigilOf(string $value, int $at): string
    {
        $before = $at > 0 ? $value[$at - 1] : '';

        return $before === '!' || $before === '^' ? $before : '';
    }

    /**
     * The start and the end of the run of brackets around `at`, each with an image or footnote sigil at most.
     *
     * @return array{int, int}
     */
    private static function bracketRun(string $value, int $at): array
    {
        $inRun = static fn (int $k): bool => ($value[$k] ?? '') === '['
            || ((($value[$k] ?? '') === '!' || ($value[$k] ?? '') === '^') && ($value[$k + 1] ?? '') === '[');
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
    private static function escapeLabels(Check $c, Node $node, int $at, int $end): void
    {
        $value = $node->value ?? '';
        for ($k = $at + 1; $k < $end; $k++) {
            if ($value[$k] !== '[') {
                continue;
            }
            if (($value[$k + 1] ?? '') !== '^' || $k + 2 >= $end) {
                return;
            }
            self::escapeAt($c, $node, $k);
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
            if ($char === '`' && $slashes % 2 === 0) {
                $lastBare = $at;
            }
            $slashes = $char === '\\' ? $slashes + 1 : 0;
        }

        return [$offsets, $lastBare];
    }

    /**
     * C2-W-088: each equal-length run before the last one becomes the next opener when the one before it is escaped.
     */
    private static function escapeFollowingRuns(Check $c, Node $node, int $from, int $width): void
    {
        $value = $node->value ?? '';
        $starts = [];
        for ($start = strpos($value, '`', min($from, strlen($value))); $start !== false;) {
            $end = $start + 1;
            while (($value[$end] ?? '') === '`') {
                $end++;
            }
            if ($end - $start !== $width) {
                return;
            }
            $starts[] = $start;
            $start = $end >= strlen($value) ? false : strpos($value, '`', $end);
        }
        $startsCount = count($starts);
        for ($at = 0; $at + 1 < $startsCount; $at++) {
            self::escapeAt($c, $node, $starts[$at]);
        }
    }
}
