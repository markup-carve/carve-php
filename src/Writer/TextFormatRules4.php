<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text as TextNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\UnicodeTables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @internal
 */
trait TextFormatRules4
{
    /**
     * Whether `$head` can start the body of an autolink or a cross-reference.
     *
     * @param string $head
     *
     * @return bool
     */
    protected static function bodyStarts(string $head): bool
    {
        $n = strlen($head);
        if ($head[0] === Atom::XREF[1]) {
            return $n === 1 || $head[1] === Atom::XREF[2];
        }
        $local = strspn($head, Tables::AUTOLINK_EMAIL_CHARS);
        if (
            $local === $n || ($head[$local] === Atom::EMAIL_SEPARATOR
            && strspn($head, Tables::AUTOLINK_EMAIL_CHARS, $local + 1) === $n - $local - 1)
        ) {
            return true;
        }
        if (strspn($head[0], Tables::AUTOLINK_SCHEME_FIRST) === 0) {
            return false;
        }
        $colon = 1 + strspn($head, Tables::AUTOLINK_SCHEME_REST, 1);
        if ($colon === $n) {
            return true;
        }
        if ($head[$colon] !== Atom::SCHEME_SEPARATOR) {
            return false;
        }
        $end = $colon + 1 + strspn($head, Tables::AUTOLINK_URL_CHARS, $colon + 1);

        return $end === $n || ord($head[$end]) >= 0x80;
    }

    /**
     * Behind an escaped brace the mark is no braced opener's (C2-I-055). carve-js leaves it bare except where its repair
     * escapes it or writes the node bare: inside a text that starts with the brace, before another brace, before a later
     * bare mark it can pair with, or at the end of a text whose leading spaces stand before a mark, which its probe of
     * the content alone pairs with this one (C2-W-088).
     */
    protected static function pairedBehindEscapedBrace(string $value, int $i, string $ch): bool
    {
        $lead = strspn($value, ' ');
        $last = $i === strlen($value) - 1;

        return ($i === 2 && !$last) || ($value[$i + 1] ?? '') === Marks::LBRACE || self::bareMarkBehind($value, $i + 1, $ch)
            || ($lead > 0 && $last && ($value[$lead] ?? '') === $ch);
    }

    /**
     * C2-I-043: the second mark of `{//}` behind a brace left bare closes that opener, which holds nothing, and is no
     * delimiter.
     */
    protected static function emptyBracedCloser(string $value, int $i, Context $c): bool
    {
        return $i >= 2 && ($value[$i + 1] ?? '') === Marks::RBRACE && $value[$i - 1] === $value[$i] && $value[$i - 2] === Marks::LBRACE
            && ($c->escapedAt[$i - 2] ?? true) === false;
    }

    /**
     * C2-I-043, C2-I-055: the mark of `{/}` behind a brace left bare belongs to that braced opener, so it closes nothing.
     */
    protected static function bracedOpenerMark(string $value, int $i, Context $c): bool
    {
        return $i >= 1 && $value[$i - 1] === Marks::LBRACE && ($c->escapedAt[$i - 1] ?? true) === false;
    }

    /**
     * Whether `$value` holds a `$mark` from `$from` on that is no braced opener's mark (C2-I-055).
     */
    protected static function bareMarkBehind(string $value, int $from, string $mark): bool
    {
        for ($at = strpos($value, $mark, $from); $at !== false; $at = strpos($value, $mark, $at + 1)) {
            if ($value[$at - 1] !== Marks::LBRACE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Per offset of `$value`, `1` where the scan of `bracedCloserFrom()` from there meets a closer, built from the end.
     */
    protected static function closerTable(string $value, string $mark): string
    {
        $n = strlen($value);
        $table = str_repeat('0', $n + 1);
        for ($i = $n - 1; $i >= 0; $i--) {
            if ($value[$i] === Marks::LBRACE && ($value[$i + 1] ?? '') === $mark) {
                $table[$i] = $table[substr($value, $i + 2, 2) === $mark . Marks::RBRACE ? $i + 4 : $i + 2];
            } else {
                $table[$i] = $value[$i] === $mark && ($value[$i + 1] ?? '') === Marks::RBRACE ? '1' : $table[$i + 1];
            }
        }

        return $table;
    }

    /**
     * C2-I-057, C2-I-059: before `}` with a braced opener of its mark open, a mark is that opener's closer, and the
     * bare entries opened after the opener are text. Whether the mark at `$at` is a braced token: that closer, or the
     * mark of a braced opener, which it records.
     *
     * @param int $at
     * @param int $before
     * @param int $after
     * @param \Closure(int): bool|null $braced
     * @param array<int> $bracedOpen The open braced openers of the mark.
     * @param array<string, array<int>> $open
     *
     * @return bool
     */
    protected static function bracedToken(int $at, int $before, int $after, ?Closure $braced, array &$bracedOpen, array &$open): bool
    {
        if ($braced === null) {
            return false;
        }
        if ($after === Marks::RBRACE_CODE && $bracedOpen !== []) {
            $from = array_pop($bracedOpen);
            foreach (Marks::BARE as $mark) {
                while ($open[$mark] !== [] && end($open[$mark]) > $from) {
                    array_pop($open[$mark]);
                }
            }

            return true;
        }
        if ($before === Marks::LBRACE_CODE && $braced($at)) {
            $bracedOpen[] = $at;

            return true;
        }

        return false;
    }

    /**
     * C2-W-088: a symbol or an extension name may run on into the next nodes of the leaf.
     *
     * @param string $value
     * @param int $i
     * @param int $prev
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return bool
     */
    protected function colonOpens(string $value, int $i, int $prev, Context $c, int $next): bool
    {
        // A character inside the text that starts neither a symbol name nor an extension name opens nothing.
        $first = $value[$i + 1] ?? '';
        if ($first !== '' && strspn($first, self::NAME_STARTS) === 0) {
            return false;
        }
        $own = strlen($value);
        $len = strspn($value, Tables::SIGIL_SYMBOL_REST, $i + 1);
        if ($i + 1 + $len === $own) {
            [$tail, $next] = self::nameOn($value, $c, $next);
            $value .= $tail;
        }
        if (self::symbolFollows($value, $i)) {
            return true;
        }
        if ($i === $own - 1 && $this->colonMeetsExtension($c->extensionNext)) {
            return true;
        }
        if ($prev === Atom::COLON_CODE && !($i > 0 && ($c->escapedAt[$i - 1] ?? false))) {
            return false;
        }
        if (!self::extensionFollows($value, $i, $next)) {
            return false;
        }
        // C2-I-094: only a closed extension forms, so its colon takes the backslash where its bracket pairs.
        $bracket = $i + 1 + strspn($value, Tables::SIGIL_INLINE_EXTENSION_REST, $i + 2) + 1;

        return $bracket >= $own || $c->here < 0 || ($this->extensionCloses($c)[$c->here + $bracket] ?? true);
    }

    /**
     * C2-I-129: whether a colon that opens a form takes a backslash before `$next`. The text of a written fallback can
     * complete `:name[` with what follows it, but behind an escaped colon its own colon would open an extension.
     */
    private function colonMeetsExtension(?InlineExtension $next): bool
    {
        if ($next === null || $this->read->spellsExtension($next)) {
            return $next !== null;
        }
        foreach ($next->fallback ?? [] as $item) {
            if (!$this->read->standsBetween($item)) {
                return !$item instanceof TextNode || preg_match('/^:[A-Za-z_]/', $item->value) !== 1;
            }
        }

        return true;
    }

    /**
     * For each `[` of the flat leaf, whether a `]` may pair it: one of the text, or one a later node may spell. One
     * pass per leaf, so a run of unclosed extensions stays linear.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, bool>
     */
    protected function extensionCloses(Context $c): array
    {
        $flat = (string)$c->flat;
        if ($c->extensionCloses !== null && $c->extensionCloses[0] === $flat) {
            return $c->extensionCloses[1];
        }
        $closes = [];
        $open = [];
        $lastNode = -1;
        $n = strlen($flat);
        for ($k = 0; $k < $n; $k++) {
            $ch = $flat[$k];
            if ($ch === Atom::OPEN) {
                $open[] = $k;
            } elseif ($ch === Atom::CLOSE) {
                $at = array_pop($open);
                if ($at !== null) {
                    $closes[$at] = true;
                }
            } elseif ($ch === "\0" && !isset($c->flatAtoms[$k]) && $this->holdsCloser($c->flatNodes[$k] ?? null)) {
                $lastNode = $k;
            }
        }
        foreach ($open as $at) {
            $closes[$at] = $at < $lastNode;
        }
        $c->extensionCloses = [$flat, $closes];

        return $closes;
    }

    /**
     * Whether the written form of a node may hold a `]` that pairs an outer bracket, as `SEALED` reads it: attributes
     * add none. A list of nodes holds one where one of its nodes does.
     *
     * @param mixed $node
     *
     * @return bool
     */
    protected function holdsCloser(mixed $node): bool
    {
        if (!$node instanceof Node && !is_array($node)) {
            return true;
        }

        $type = $node instanceof Node ? $this->read->kind($node) : null;
        if ($type instanceof NodeType && isset(self::SEALED[$type->value])) {
            return false;
        }
        foreach ($this->read->fields($node) as $key => $value) {
            // An attribute value stands inside its braces, where no `]` closes an outer bracket.
            if ($key === 'attrs' || $key === 'type') {
                continue;
            }
            if (
                is_string($value) ? str_contains($value, Atom::CLOSE)
                : ($value instanceof Node || is_array($value)) && $this->holdsCloser($value)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The leaf behind the text, spelled as written, up to and with the first character no symbol name holds, and the
     * first character after that; at a node that is no atom, nothing more and that node's first character.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return array{0: string, 1: int}
     */
    protected static function nameOn(string $value, Context $c, int $next): array
    {
        if ($c->here < 0) {
            return ['', $next];
        }
        $flat = (string)$c->flat;
        $n = strlen($flat);
        $out = '';
        for ($at = $c->here + strlen($value); $at < $n; $at++) {
            if ($flat[$at] !== "\0") {
                $out .= $flat[$at];
                if (!str_contains(Tables::SIGIL_SYMBOL_REST, $flat[$at])) {
                    return [$out, $at + 1 < $n && $flat[$at + 1] !== "\0" ? ord($flat[$at + 1]) : -1];
                }

                continue;
            }
            if (!isset($c->flatAtoms[$at])) {
                return [$out, $c->flatFirst[$at] ?? -1];
            }
            $out .= $c->flatAtoms[$at];
            if (strspn($c->flatAtoms[$at], Tables::SIGIL_SYMBOL_REST) < strlen($c->flatAtoms[$at])) {
                return [$out, -1];
            }
        }

        return [$out, $next];
    }

    /**
     * The `$length` characters from `$from`, read on into the leaf behind the text: its text and the spelling of its
     * atoms, then the first character of a node that is no atom.
     *
     * @param string $value
     * @param int $from
     * @param int $length
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    protected static function ahead(string $value, int $from, int $length, Context $c, int $next): string
    {
        $out = substr($value, $from, $length);
        if (strlen($out) === $length) {
            return $out;
        }
        if ($c->here < 0) {
            return $out . ($next >= 0 && $next < 0x80 ? chr($next) : '');
        }
        $flat = (string)$c->flat;
        $n = strlen($flat);
        for ($at = $c->here + strlen($value); $at < $n; $at++) {
            if (strlen($out) >= $length) {
                break;
            }
            if ($flat[$at] !== "\0") {
                $out .= $flat[$at];
            } elseif (isset($c->flatAtoms[$at])) {
                $out .= $c->flatAtoms[$at];
            } else {
                $first = $c->flatFirst[$at] ?? -1;

                return $out . ($first >= 0 && $first < 0x80 ? chr($first) : '');
            }
        }

        return substr($out, 0, $length);
    }

    /**
     * C2-W-095: a text after an atom whose spelling, with the start of the text, spells a longer replaced run (`--`
     * and `>`, `<=` and `>`). The atom reads first, so a run that starts inside its spelling does not form.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return bool
     */
    protected static function atomRunGoesOn(string $value, Context $c, int $next): bool
    {
        if ($c->here < 1 || !isset($c->flatAtoms[$c->here - 1]) || !str_contains(self::RUN_CHARACTERS, $value[0])) {
            return false;
        }
        $spelled = $c->flatAtoms[$c->here - 1];
        $text = self::ahead($value, 0, 3, $c, $next);
        $n = strlen($spelled);
        foreach (Tables::SMART_RUNS_BY_FIRST[$spelled[0] ?? ''] ?? [] as $run) {
            if (strlen($run) > $n && str_starts_with($run, $spelled) && str_starts_with($text, substr($run, $n))) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-093: `:`, a symbol name and `:`.
     *
     * @param string $value
     * @param int $i
     *
     * @return bool
     */
    protected static function symbolFollows(string $value, int $i): bool
    {
        if (strspn($value, Tables::SIGIL_SYMBOL_FIRST, $i + 1, 1) !== 1) {
            return false;
        }
        $close = $i + 2 + strspn($value, Tables::SIGIL_SYMBOL_REST, $i + 2);

        return ($value[$close] ?? '') === Atom::SYMBOL_END && !str_contains(Atom::SYMBOL_TRIM, $value[$close - 1]);
    }

    /**
     * C2-I-094, C2-W-095: `:`, an inline extension name and `[`, which may be the first character of the next node.
     *
     * @param string $value
     * @param int $i
     * @param int $next
     *
     * @return bool
     */
    protected static function extensionFollows(string $value, int $i, int $next): bool
    {
        if (strspn($value, Tables::SIGIL_INLINE_EXTENSION_FIRST, $i + 1, 1) !== 1) {
            return false;
        }
        $len = 1 + strspn($value, Tables::SIGIL_INLINE_EXTENSION_REST, $i + 2);

        $end = $i + 1 + $len;

        if (str_contains(Atom::EXTENSION_TRIM, $value[$end - 1])) {
            return false;
        }

        return $end < strlen($value) ? $value[$end] === Atom::EXTENSION_TAIL : $next === Atom::EXTENSION_TAIL_CODE;
    }

    protected static function sigilName(string $value, int $i, Context $c, int $next): bool
    {
        if (strspn($value, self::NAME, $i + 1) < strlen($value) - $i - 1) {
            return self::nameFollows($value, $i, $next);
        }
        [$tail, $after] = self::runOn($value, $c, $next);

        return self::nameFollows($value . $tail, $i, $after);
    }

    /**
     * C2-I-092: a letter, number or mark outside ASCII behind the run of a name makes its sigil start no form.
     *
     * @param int $cp
     *
     * @return bool
     */
    public static function endsNoName(int $cp): bool
    {
        return $cp >= 0x80 && (Chars::isWord($cp) || Chars::inRanges($cp, UnicodeTables::UNICODE_MARK_RANGES));
    }

    protected static function isLetterOrNumber(int $cp): bool
    {
        return $cp >= 0 && Chars::isWord($cp);
    }

    /**
     * C2-I-092: what a name at the end of the text reads on into, where the leaf is known: the spelling of each atom
     * behind the text and the text behind that atom, up to the first character that ends the name; and the first
     * character after that, the first character of a node that is no atom, or -1 at the end of the leaf.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next The first character after the text.
     *
     * @return array{0: string, 1: int}
     */
    protected static function runOn(string $value, Context $c, int $next): array
    {
        $flat = (string)$c->flat;
        $at = $c->here + strlen($value);
        if ($c->here < 0 || !isset($c->flatAtoms[$at])) {
            return ['', $next];
        }
        $out = '';
        while (isset($c->flatAtoms[$at])) {
            $node = strpos($flat, "\0", $at + 1);
            $stop = $node === false ? strlen($flat) : $node;
            $text = substr($flat, $at + 1, $stop - $at - 1);
            $out .= $c->flatAtoms[$at] . $text;
            if ($node === false) {
                return [$out, -1];
            }
            if (strspn($text, self::NAME) < strlen($text) || strspn($c->flatAtoms[$at], self::NAME) < strlen($c->flatAtoms[$at])) {
                return [$out, -1];
            }
            $at = $node;
        }

        return [$out, $c->flatFirst[$at] ?? -1];
    }

    /**
     * C2-I-092: runs of letters, digits, `_` and `-` joined by single dots, holding a letter. A name that runs on into
     * a node that is no atom counts as one, since that node may continue it.
     *
     * @param string $value The text, followed by the spelling it reads on into.
     * @param int $i
     * @param int $next The first character after `$value`.
     *
     * @return bool
     */
    protected static function nameFollows(string $value, int $i, int $next): bool
    {
        // A dot only joins two runs, so no name starts with one.
        if (($value[$i + 1] ?? '') === Atom::JOINER || ($i + 1 === strlen($value) && $next === Atom::JOINER_CODE)) {
            return false;
        }
        $len = strspn($value, self::NAME, $i + 1);
        $end = $i + 1 + $len;
        if ($len > 0 && self::endsNoName($end < strlen($value) ? Chars::at($value, $end) : $next)) {
            return false;
        }
        $runsOn = $end === strlen($value) && $next >= 0 && $next < 0x80 && str_contains(self::NAME, chr($next));
        if ($len === 0) {
            return $runsOn;
        }
        $run = substr($value, $i + 1, $len);
        $double = strpos($run, Atom::JOINER . Atom::JOINER);
        $name = $double === false ? $run : substr($run, 0, $double);

        return preg_match('/[a-zA-Z]/', $name) === 1 || ($runsOn && $double === false);
    }

    /**
     * C2-W-146, C2-W-092: a caret, a space and content stay text that `unattached-caption` reports, so the caret takes
     * the backslash as an own escape whether or not the line would attach. Null where the other line rules decide.
     *
     * @param string $line
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return int|null
     */
    protected function caretLineMark(string $line, Context $c): ?int
    {
        if ($line[0] !== Shape::CAPTION) {
            return null;
        }
        if (
            ($line[1] ?? '') === ' ' && ($c->beforeHardBreak || trim(substr($line, 2), " \t") !== '')
            && !$this->onlyLineCommentBehind($c)
        ) {
            $c->caretLine = true;

            return 0;
        }

        return $c->inLineBlock ? -1 : null;
    }
}
