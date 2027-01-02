<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Writer\Check\Compare;

/**
 * The Markdown spellings both Markdown exports write: escapes, delimiter flanking, code spans, attribute and line protection.
 *
 * @internal
 */
final class MarkdownSyntax
{
    /**
     * The characters `escapeText()` may escape.
     *
     * @var string
     */
    public const TEXT_SPECIAL = '_\\`*~[]<&';

    /**
     * The punctuation bits of `punctuationReaders()`: CommonMark 0.31, cmark-gfm 0.29 and micromark.
     *
     * @var int
     */
    private const EVERY_READER = 7;

    /**
     * @var array<string>
     */
    private const INTERRUPTERS = [
        '/^>/u', '/^#{1,6}(?:[ \t]|$)/u', '/^(?:`{3,}|~{3,})/u', '/^[-*+][ \t]+\S/u', '/^1[.)][ \t]+\S/u', '/^(?:\*[ \t]*){3,}$/u',
    ];

    /**
     * Drops what the target cannot carry: CR, DEL and the C1 range. The other C0 controls are content.
     *
     * @param string $text
     *
     * @return string
     */
    public static function clean(string $text): string
    {
        return (string)preg_replace('/[\r\x{7f}-\x{9f}]/u', '', $text);
    }

    public static function escapeHtml(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], self::clean($text));
    }

    public static function escapeRawHtml(string $text): string
    {
        return str_replace('\\&', '&', self::escapeText(self::escapeHtml($text)));
    }

    public static function underscorePairingView(string $text): string
    {
        $view = '';
        $backslashes = 0;
        for ($at = 0, $length = strlen($text); $at < $length; $at++) {
            $char = $text[$at];
            $view .= $char === '_' && $backslashes % 2 === 1 ? '~' : $char;
            $backslashes = $char === '\\' ? $backslashes + 1 : 0;
        }

        return $view;
    }

    public static function escapeAttribute(string $text): string
    {
        return str_replace('"', '&quot;', self::escapeHtml($text));
    }

    /**
     * Backslash-escapes the characters that would read as Markdown inside a line. An underscore between two letters
     * or digits cannot open or close emphasis, so it stays as written; a `<` is escaped only where it could open HTML.
     * An escaped `]` already keeps a bracket from forming a link, so `[` is escaped only inside a link label.
     *
     * @param string $text
     * @param bool $label
     * @param array<int, true>|null $paired Byte positions of the underscores that could pair; null pairs the text alone.
     * @param array<int, true>|null $autolinks Byte positions of the text that would open a GFM autolink.
     * @param int $base The offset of `$text` in the text the positions count in.
     *
     * @return string
     */
    public static function escapeText(
        string $text,
        bool $label = false,
        ?array $paired = null,
        ?array $autolinks = null,
        int $base = 0,
    ): string {
        $value = self::clean($text);
        $paired ??= str_contains($value, '_') ? self::pairedUnderscores($value) : [];

        return (string)preg_replace_callback(
            $autolinks === null ? '/[_\\\\`*~\]\[<&]/' : '/[_\\\\`*~\]\[<&:.@]/',
            static function (array $m) use ($value, $label, $paired, $autolinks, $base): string {
                [$ch, $at] = $m[0];
                if ($ch === ':' || $ch === '.' || $ch === '@') {
                    // Both GFM readers link an address whatever escape its `@` takes, so an empty comment splits it.
                    return isset($autolinks[$base + $at]) ? ($ch === '@' ? '<!---->@' : '\\' . $ch) : $ch;
                }
                if ($ch === '_') {
                    return isset($paired[$base + $at]) ? '\_' : '_';
                }
                if ($ch === '[') {
                    return $label ? '\[' : '[';
                }
                if ($ch === '<') {
                    return preg_match('~^[A-Za-z/!?]~', substr($value, $at + 1, 1)) === 1 ? '\<' : '<';
                }
                if ($ch === '&') {
                    return preg_match('/^&(?:#[0-9]{1,7};|#[xX][0-9a-fA-F]{1,6};|[A-Za-z][A-Za-z0-9]*;)/', substr($value, $at, 40)) === 1
                    ? '\&' : '&';
                }

                return '\\' . $ch;
            },
            $value,
            flags: PREG_OFFSET_CAPTURE,
        );
    }

    /**
     * The UTF-8 character that ends before byte `$at`.
     *
     * @param string $s
     * @param int $at
     *
     * @return string
     */
    public static function charBefore(string $s, int $at): string
    {
        if ($at <= 0) {
            return '';
        }
        $start = $at - 1;
        while ($start > 0 && (ord($s[$start]) & 0xC0) === 0x80) {
            $start--;
        }

        return substr($s, $start, $at - $start);
    }

    /**
     * The UTF-8 character that starts at byte `$at`.
     *
     * @param string $s
     * @param int $at
     *
     * @return string
     */
    public static function charAt(string $s, int $at): string
    {
        if ($at >= strlen($s)) {
            return '';
        }
        $lead = ord($s[$at]);
        $len = $lead < 0x80 ? 1 : ($lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : 2));

        return substr($s, $at, $len);
    }

    public static function escapeTitle(string $title): string
    {
        $value = self::clean($title);
        if (str_contains($value, '&')) {
            $value = (string)preg_replace('/&(?=#[0-9]{1,8};|#[xX][0-9a-fA-F]{1,8};|[a-zA-Z][a-zA-Z0-9]{0,31};)/', '&amp;', $value);
        }

        return (string)preg_replace('/[\\\\"]/', '\\\\$0', $value);
    }

    /**
     * A link or image destination: spaces, angle brackets and pipes percent-encoded, parentheses escaped, and every
     * ampersand that opens a character reference escaped, since a reader decodes those before it reads the scheme.
     *
     * @param string $url
     *
     * @return string
     */
    public static function destinationText(string $url): string
    {
        $value = self::clean($url);
        $pipes = str_contains($value, '|');
        $out = (string)preg_replace_callback('/[ ()<>\\\\|\n]/', static fn (array $m): string => match ($m[0][0]) {
            // A backslash before punctuation, or before the parenthesis that closes the destination, is escaped itself.
            '\\' => $pipes ? '%5C' : (Compare::isAsciiPunctuation($value[$m[0][1] + 1] ?? ')') ? '\\\\' : '\\'),
            '|' => '%7C',
            ' ' => '%20',
            "\n" => '%0A',
            '<' => '%3C',
            '>' => '%3E',
            default => '\\' . $m[0][0],
        }, $value, flags: PREG_OFFSET_CAPTURE);

        return (string)preg_replace('/&(?=#[0-9]{1,8};|#[xX][0-9a-fA-F]{1,8};|[a-zA-Z][a-zA-Z0-9]{0,31};)/', '&amp;', $out);
    }

    /**
     * The HTML attributes of `$attrs`, for an element this target writes as inline HTML.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param array<string> $base
     *
     * @return string
     */
    public static function htmlAttributes(?Attrs $attrs, array $base = []): string
    {
        $attrs = $attrs instanceof Attrs ? $attrs : null;
        $out = '';
        if ($attrs?->id !== null) {
            $out .= ' id="' . self::escapeAttribute($attrs->id) . '"';
        }
        $classes = $base;
        foreach ($attrs->classes ?? [] as $name) {
            if (!in_array($name, $base, true)) {
                $classes[] = $name;
            }
        }
        if ($classes !== []) {
            $out .= ' class="' . self::escapeAttribute(implode(' ', $classes)) . '"';
        }
        foreach ($attrs->pairs ?? [] as [$key, $value]) {
            if (preg_match('/^[A-Za-z_:][A-Za-z0-9_.:-]*$/', $key) === 1 && preg_match('/^on/i', $key) !== 1) {
                $out .= ' ' . $key . '="' . self::escapeAttribute($value) . '"';
            }
        }

        return $out;
    }

    public static function hasAttributes(?Attrs $attrs): bool
    {
        return $attrs instanceof Attrs && ($attrs->id !== null || $attrs->classes !== [] || $attrs->pairs !== []);
    }

    /**
     * A delimiter run followed by whitespace does not open emphasis (CommonMark 6.2), so the spaces at the edges of the
     * content move outside the delimiters. Content of spaces only has no delimiter form and takes the HTML element.
     *
     * @param string $inner
     * @param string $delimiter
     * @param string $tag
     *
     * @return string
     */
    public static function delimited(string $inner, string $delimiter, string $tag): string
    {
        preg_match('/^\p{White_Space}*/u', $inner, $lm);
        $lead = $lm[0] ?? '';
        $rest = substr($inner, strlen($lead));
        preg_match('/\p{White_Space}*$/uD', $rest, $tm);
        $trail = $tm[0] ?? '';
        $core = substr($rest, 0, strlen($rest) - strlen($trail));
        if ($core === '') {
            return $inner === '' ? '' : '<' . $tag . '>' . $inner . '</' . $tag . '>';
        }
        // A final hard break after a closing delimiter would end the paragraph and read as a backslash.
        if (str_ends_with($core, '\\') && str_starts_with($trail, "\n")) {
            return $lead . '<' . $tag . '>' . $core . '</' . $tag . '>' . $trail;
        }

        return $lead . $delimiter . $core . $delimiter . $trail;
    }

    /**
     * Literal underscores need an escape only where a later underscore can close a GFM emphasis run.
     *
     * @param string $value
     *
     * @return array<int, true>
     */
    public static function pairedUnderscores(string $value): array
    {
        $open = [];
        $close = [];
        if (substr_count($value, '_') < 2) {
            return [];
        }
        for ($at = strpos($value, '_'); $at !== false; $at = strpos($value, '_', $at + 1)) {
            $before = $at === 0 ? '' : (ord($value[$at - 1]) < 0x80 ? $value[$at - 1] : self::charBefore($value, $at));
            $next = $value[$at + 1] ?? '';
            $after = $next === '' || ord($next) < 0x80 ? $next : self::charAt($value, $at + 1);
            $roles = self::underscoreRoles($before, $after);
            if (($roles & 1) !== 0) {
                $open[] = $at;
            }
            if (($roles & 2) !== 0) {
                $close[] = $at;
            }
        }
        $paired = [];
        if ($open === [] || $close === []) {
            return $paired;
        }
        $lastClose = $close[count($close) - 1];
        foreach ($open as $at) {
            if ($at < $lastClose) {
                $paired[$at] = true;
            }
        }
        foreach ($close as $at) {
            if ($at > $open[0]) {
                $paired[$at] = true;
            }
        }

        return $paired;
    }

    /**
     * The emphasis roles (1 open, 2 close) of an underscore between `$before` and `$after`, joined over every reader.
     *
     * @param string $before
     * @param string $after
     *
     * @return int
     */
    private static function underscoreRoles(string $before, string $after): int
    {
        $beforeEdge = $before === '' || (strlen($before) === 1 ? ctype_space($before) : self::isSpace($before));
        $afterEdge = $after === '' || (strlen($after) === 1 ? ctype_space($after) : self::isSpace($after));
        $beforePunctuation = strlen($before) === 1 ? (ctype_punct($before) ? self::EVERY_READER : 0) : self::punctuationReaders($before);
        $afterPunctuation = strlen($after) === 1 ? (ctype_punct($after) ? self::EVERY_READER : 0) : self::punctuationReaders($after);
        $roles = 0;
        // An underscore one reader pairs needs its escape (carve#7180); readers that agree are decided once.
        $uniform = ($beforePunctuation === 0 || $beforePunctuation === self::EVERY_READER)
            && ($afterPunctuation === 0 || $afterPunctuation === self::EVERY_READER);
        $last = $uniform ? 1 : self::EVERY_READER;
        for ($reader = 1; $reader <= $last; $reader <<= 1) {
            $punctuationBefore = ($beforePunctuation & $reader) !== 0;
            $punctuationAfter = ($afterPunctuation & $reader) !== 0;
            $left = !$afterEdge && (!$punctuationAfter || $beforeEdge || $punctuationBefore);
            $right = !$beforeEdge && (!$punctuationBefore || $afterEdge || $punctuationAfter);
            $roles |= ($left && (!$right || $punctuationBefore) ? 1 : 0) | ($right && (!$left || $punctuationAfter) ? 2 : 0);
        }

        return $roles;
    }

    /**
     * A backslash at the end of the content reads as text, so the last hard break that only whitespace follows in its
     * inline list is `<br>`; with nothing visible before it, an empty comment keeps a lone `<br>` from opening an HTML block.
     *
     * @param string $out
     * @param int $at
     *
     * @return string
     */
    public static function terminalBreak(string $out, int $at): string
    {
        $rest = substr($out, $at + 2);
        if (strspn($rest, " \t\r\n") !== strlen($rest)) {
            return $out;
        }
        $before = substr($out, 0, $at);

        return $before . (strspn($before, " \t\r\n") !== strlen($before) ? '<br>' : '<br><!---->') . $rest;
    }

    /**
     * CommonMark 6.2: whether a run between `$before` and `$after` (empty at a line edge) can open or close for every
     * reader (or, with `$anyReader`, for at least one); each reader that counts the inside character as punctuation
     * needs punctuation or an edge outside.
     *
     * @param string $before
     * @param string $after
     * @param bool $opening
     * @param bool $anyReader
     *
     * @return bool
     */
    public static function flanks(string $before, string $after, bool $opening, bool $anyReader = false): bool
    {
        $inside = $opening ? $after : $before;
        $outside = $opening ? $before : $after;
        if (self::isEdge($inside)) {
            return false;
        }
        $insidePunctuation = self::punctuationReaders($inside);
        if ($insidePunctuation === 0 || self::isEdge($outside)) {
            return true;
        }

        $refusing = $insidePunctuation & ~self::punctuationReaders($outside);

        return $anyReader ? $refusing !== self::EVERY_READER : $refusing === 0;
    }

    /**
     * carve#7180: a bit per reader that counts the code point `$ch` as punctuation. CommonMark 0.31 (1) counts Unicode P
     * and S; cmark-gfm 0.29 (2, GitHub) only ASCII punctuation and P; micromark (4, the GFM importer) tests one UTF-16
     * unit, so an astral character is a letter there.
     *
     * @param string $ch
     *
     * @return int
     */
    private static function punctuationReaders(string $ch): int
    {
        $length = strlen($ch);
        if ($length === 0) {
            return 0;
        }
        if ($length === 1) {
            return ctype_punct($ch) ? self::EVERY_READER : 0;
        }
        if (!self::isPunctuation($ch)) {
            return 0;
        }

        return 1 | (preg_match('/^\p{P}$/u', $ch) === 1 ? 2 : 0) | ($length < 4 ? 4 : 0);
    }

    private static function isEdge(string $ch): bool
    {
        return $ch === '' || (strlen($ch) === 1 ? ctype_space($ch) : self::isSpace($ch));
    }

    private static function isSpace(string $ch): bool
    {
        return preg_match('/^\p{White_Space}$/u', $ch) === 1;
    }

    private static function isPunctuation(string $ch): bool
    {
        return preg_match('/^[\p{P}\p{S}]$/u', $ch) === 1;
    }

    /**
     * carve#7182: the content of a mark's delimited run whose edge spaces `delimitedNode()` moved outside it.
     *
     * @param string $delimiter
     * @param string $written
     * @param string $lead
     * @param string $trail
     *
     * @return string|null
     */
    public static function movedSpaceRun(string $delimiter, string $written, string &$lead, string &$trail): ?string
    {
        if (preg_match('/^(\p{White_Space}*)(.*?)(\p{White_Space}*)$/suD', $written, $m) !== 1) {
            return null;
        }
        [, $lead, $run, $trail] = $m;
        $n = strlen($delimiter);
        if (!str_starts_with($run, $delimiter) || !str_ends_with($run, $delimiter) || strlen($run) <= $n * 2) {
            return null;
        }

        return substr($run, $n, -$n);
    }

    /**
     * A code span whose fence is longer than any backtick run inside; a tab or a line break needs the HTML element, and so
     * does `\|` in a table cell: readers disagree on which backslash of `\\|` keeps the pipe in the cell.
     *
     * @param string $value
     * @param bool $element Whether it takes the HTML element in any case.
     *
     * @return string
     */
    public static function codeSpan(string $value, bool $element = false): string
    {
        $content = self::clean($value);
        if ($content === '') {
            return '<code></code>';
        }
        // Markdown reads the text between two HTML tags, so every ASCII punctuation character is a reference there; an
        // empty comment around a line break keeps the line from opening a block, and after `@` from forming an autolink.
        if ($element || strpbrk($content, "\n\t") !== false) {
            return '<code>' . preg_replace_callback(
                '/[\n\t\x20-\x2f\x3a-\x40\x5b-\x60\x7b-\x7e]/',
                static fn (array $m): string => $m[0] === "\n" ? '<!---->&#10;<!---->'
                    : '&#' . ord($m[0]) . ';' . ($m[0] === '@' ? '<!---->' : ''),
                $content,
            ) . '</code>';
        }
        $longest = 0;
        if (preg_match_all('/`+/', $content, $runs) > 0) {
            foreach ($runs[0] as $run) {
                $longest = max($longest, strlen($run));
            }
        }
        $fence = str_repeat('`', $longest + 1);
        $spaced = str_starts_with($content, ' ') && str_ends_with($content, ' ') && trim($content, ' ') !== '';
        $pad = str_starts_with($content, '`') || str_ends_with($content, '`') || $spaced;

        return $pad ? $fence . ' ' . $content . ' ' . $fence : $fence . $content . $fence;
    }

    /**
     * `decodeURIComponent`, or the fragment as written where it does not decode to UTF-8.
     *
     * @param string $fragment
     *
     * @return string
     */
    public static function safeDecode(string $fragment): string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $fragment) === 1) {
            return $fragment;
        }
        $decoded = rawurldecode($fragment);

        return preg_match('//u', $decoded) === 1 ? $decoded : $fragment;
    }

    /**
     * A link label needs odd backslash parity before a bracket; preserve a key that already supplies it.
     */
    public static function escapeLabelBrackets(string $key): string
    {
        $out = '';
        $slashes = 0;
        for ($i = 0, $length = strlen($key); $i < $length; $i++) {
            $ch = $key[$i];
            if ($ch === '\\') {
                $slashes++;
                $out .= $ch;

                continue;
            }
            if (($ch === '[' || $ch === ']') && $slashes % 2 === 0) {
                $out .= '\\';
            }
            $out .= $ch;
            $slashes = 0;
        }

        return $out;
    }

    /**
     * Keeps a paragraph line from reading as a block of its own: a list marker, a quote, a heading, a thematic break, a
     * setext underline, or code by its indentation. Spaces and tabs at the edges of a line are layout and go.
     *
     * @param string $line
     * @param bool $first
     *
     * @return string
     */
    public static function protectLine(string $line, bool $first): string
    {
        $text = rtrim(ltrim($line, " \t"), " \t");
        // A hard break keeps its backslash as the last character of the line, with no space before it.
        $backslashes = strlen($text) - strlen(rtrim($text, '\\'));
        if ($backslashes % 2 === 1) {
            $text = rtrim(substr($text, 0, -1), " \t") . '\\';
        }
        if ($text === '') {
            return $text;
        }
        $text = (string)preg_replace(
            [
                '/^\|/u',
                $first ? '/^([-+])(?=[ \t]|$)/u' : '/^([-+])(?=[ \t]+\S)/u',
                '/^(\d{1,9})([.)])(?=[ \t]|$)/u',
                '/^>/u',
                '/^(#{1,6})(?=[ \t]|$)/u',
                '/^(\[\^(?:[^\]\\\\]|\\\\.)+\]):/u',
            ],
            ['\\\\|', '\\\\$1', '$1\\\\$2', '\\\\>', '\\\\$1', '$1\\\\:'],
            $text,
            1,
        );
        if (preg_match('/^([-_*])(?:[ \t]*\1){2,}[ \t]*$/uD', $text) === 1) {
            $text = '\\' . $text;
        } elseif (!$first && preg_match('/^(?:=+|-+)[ \t]*$/uD', $text) === 1) {
            $text = '\\' . $text;
        }

        return $text;
    }

    private static function isDelimiterRow(string $line, string $above): bool
    {
        if (preg_match('/^[ \t|:-]+$/uD', $line) !== 1) {
            return false;
        }
        $cellsText = trim($line);
        if (str_starts_with($cellsText, '|')) {
            $cellsText = substr($cellsText, 1);
        }
        if (str_ends_with($cellsText, '|')) {
            $cellsText = substr($cellsText, 0, -1);
        }
        $cells = explode('|', $cellsText);
        if (count($cells) > 1 && !str_contains($above, '|')) {
            return false;
        }
        foreach ($cells as $cell) {
            if (preg_match('/^:?-+:?$/uD', trim($cell)) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Protects each line of a paragraph from opening a Markdown block or table.
     *
     * @return list<string>
     */
    public static function protectLines(string $text): array
    {
        $lines = explode("\n", $text);
        $out = [];
        $first = true;
        $above = '';
        foreach ($lines as $at => $line) {
            $written = self::protectLine($line, $first);
            $first = $first && $written === '';
            if (str_starts_with($written, '|') && isset($lines[$at + 1]) && self::isDelimiterRow($lines[$at + 1], $line)) {
                $written = '\\' . $written;
            }
            if ($above !== '' && !str_starts_with($written, '\\') && self::isDelimiterRow($line, $above)) {
                $pipe = strpos($written, '|');
                $written = $pipe === false ? '\\' . $written : substr_replace($written, '\\|', $pipe, 1);
            }
            $out[] = $written;
            // A line that writes nothing is dropped, so the row below it stands under the line before it.
            $above = $written === '' ? $above : $line;
        }

        return $out;
    }

    public static function rawParagraphs(string $text): string
    {
        $parts = preg_split('/(\n(?:[ \t]*+\n)++)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $text;
        }

        return implode('', array_map(static fn (string $part): string => implode("\n", self::protectLines($part)), $parts));
    }

    public static function paragraphText(string $text): string
    {
        $content = str_ends_with($text, "\n") ? rtrim($text, "\n") : $text;
        $lines = self::protectLines($content);
        $last = count($lines) - 1;
        $out = [];
        foreach ($lines as $at => $line) {
            if ($line !== '' || $at === $last) {
                $out[] = $line;
            }
        }

        return implode("\n", $out);
    }

    /**
     * `$text` on a line of its own in bold, or nothing where it is empty.
     *
     * @param string $text
     *
     * @return string
     */
    public static function strongLine(string $text): string
    {
        $run = self::trimSpace(self::delimited(str_replace("\n", ' ', $text), '**', 'strong'));

        return $run === '' ? '' : $run . "\n\n";
    }

    /**
     * Spaces, tabs and line ends at both ends; a non-ASCII space is content and stays, as in 0.1 (CARVE-P11-055).
     *
     * @param string $text
     *
     * @return string
     */
    public static function trimSpace(string $text): string
    {
        return trim($text, " \t\n\r");
    }

    public static function trimEndSpace(string $text): string
    {
        return rtrim($text, " \t\n\r");
    }

    public static function quote(string $inner): string
    {
        $lines = explode("\n", rtrim($inner, "\n"));

        return implode("\n", array_map(static fn (string $line): string => $line === '' ? '>' : '> ' . $line, $lines)) . "\n\n";
    }

    /**
     * Puts `$marker` before the first line and indents the others by `$pad`; an empty line takes no indentation.
     *
     * @param string $marker
     * @param string $content
     * @param int $pad
     *
     * @return string
     */
    public static function withMarker(string $marker, string $content, int $pad): string
    {
        $lines = explode("\n", rtrim($content, "\n"));
        $indent = str_repeat(' ', $pad);
        $out = [];
        foreach ($lines as $at => $line) {
            $out[] = $at === 0 ? self::trimEndSpace($marker . $line) : ($line === '' ? '' : $indent . $line);
        }

        return implode("\n", $out) . "\n";
    }

    public static function lastLine(string $text): string
    {
        $last = '';
        foreach (explode("\n", $text) as $line) {
            if (trim($line) !== '') {
                $last = $line;
            }
        }

        return $last;
    }

    /**
     * Whether a tight item may write `$written` right under the block above, with no blank line that makes it loose.
     *
     * @param string $written
     * @param bool $tableMayFollow The block above is a paragraph, a heading, a code block or a thematic break.
     * @param bool $closedAbove The block above is a code block, a thematic break or a heading, which nothing continues.
     * @param string $aboveWritten
     *
     * @return bool
     */
    public static function separatorCanGo(string $written, bool $tableMayFollow, bool $closedAbove, string $aboveWritten): bool
    {
        $lines = explode("\n", $written, 3);
        $first = $lines[0];
        $second = $lines[1] ?? '';
        if (str_starts_with($first, '|')) {
            return preg_match('/^\|(?:[ \t]*:?-+:?[ \t]*\|)+$/D', $second) === 1 && $tableMayFollow;
        }
        if ($closedAbove) {
            return true;
        }
        if (str_starts_with($first, '>') && str_starts_with(self::lastLine($aboveWritten), '>')) {
            return false;
        }
        foreach (self::INTERRUPTERS as $opener) {
            if (preg_match($opener, $first) === 1) {
                return true;
            }
        }

        return false;
    }
}
