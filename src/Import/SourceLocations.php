<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Source ranges for imported HTML nodes. DOM's HTML5 parser does not expose source offsets, so explicit tokens are
 * matched to the copied nodes by tag and occurrence. Implied nodes have no range.
 *
 * @phpstan-type TextIndex array{
 *     byText: array<string, array{ranges: list<array{int, int}>, next: int}>,
 *     all: array{ranges: list<array{int, int, string}>, next: int}
 * }
 *
 * @internal
 */
final class SourceLocations
{
    /**
     * Tags may contain quoted greater-than signs, which do not close the token.
     *
     * @var string
     */
    public const MARKUP_TOKEN = '<\/?[A-Za-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>'
        . '|<!--(?:-?>|.*?(?:--!?>|\z))|<!doctype[^>]*>|<![^>]*(?:>|\z)|<\?[^>]*(?:>|\z)|<\/>|<\/[^A-Za-z>][^>]*(?:>|\z)';

    /**
     * @var string
     */
    public const RAW_CLOSER_TAIL = '(?=[\s/>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>';

    /**
     * A character reference that stands for ASCII whitespace.
     *
     * @var string
     */
    private const SPACE_REFERENCE = '/&(?:#(?:0*(?:9|10|12|13|32)(?![0-9])|x0*(?:9|a|c|d|20)(?![0-9a-f]));?|Tab;|NewLine;)/Ai';

    public static function assign(string $html, HtmlNode $root): SourceAnchorMatches
    {
        $scan = new SourceTokenScan();
        $tokens = $scan->scan($html);
        $marks = $scan->needsMarks($root) ? SourceMarks::read($html, $root, $tokens) : null;
        $positions = [];
        $anchors = new SourceAnchorMatches();
        $anchors->setDetachedCloses($scan->detachedFormattingCloses());
        $anchors->setRawStarts($scan->rawStarts());
        self::assignNodes($root->children, $positions, $tokens, $anchors, $marks);
        self::bound($root->children, strlen($html), new TextPopEnds($html));
        $textIndex = null;
        self::assignTextRanges($root->children, 0, strlen($html), $html, $textIndex);
        $anchors->finalizeOriginals($html);
        $anchors->matchClones($html, $tokens);
        $anchors->clearAnchors();

        return $anchors;
    }

    /**
     * Text nodes occupy the source between their neighboring markup tokens. The decoded text length cannot give that
     * range because a character reference may occupy several input bytes (C2-M-081).
     *
     * @phpstan-param TextIndex|null $textIndex
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param int $start
     * @param int $end
     * @param string $html
     * @param array<mixed>|null $textIndex
     */
    private static function assignTextRanges(array $nodes, int $start, int $end, string $html, ?array &$textIndex): int
    {
        $cursor = $start;
        foreach ($nodes as $index => $node) {
            if ($node->isText()) {
                $next = $end;
                for ($following = $index + 1, $count = count($nodes); $following < $count; $following++) {
                    if ($nodes[$following]->sourceStart >= 0) {
                        $next = min($next, $nodes[$following]->sourceStart);

                        break;
                    }
                }
                if ($node->isBlank() && $node->parent?->isElement('head') && $node->parent->sourceStart < 0) {
                    $next = self::headWhitespaceEnd($html, $cursor, $next, $node->name);
                }
                $beforeTable = isset($nodes[$index + 1]) && $nodes[$index + 1]->isElement('table');
                $markup = strpos($html, '<', $cursor);
                $needsCheck = $beforeTable || ($markup !== false && $markup < $next);
                $unmatched = $needsCheck
                    && self::sourceTextValue(substr($html, $cursor, max(0, $next - $cursor))) !== $node->name;
                $range = ($next <= $cursor || $unmatched) && $node->name !== ''
                    ? self::relocatedTextRange($html, $node->name, $cursor, $textIndex) : null;
                $node->sourceStart = $range[0] ?? self::textStart($html, $cursor, $next, $node->name);
                $node->sourceEnd = $range[1] ?? max($cursor, $next);
                $cursor = $node->sourceEnd;

                continue;
            }
            if ($node->sourceStart >= 0) {
                $cursor = max($cursor, $node->sourceEnd);
            }
            $innerStart = $node->contentStart >= 0 ? $node->contentStart : $cursor;
            $innerEnd = $node->sourceCloseStart >= 0 ? $node->sourceCloseStart : $end;
            $childEnd = self::assignTextRanges($node->children, $innerStart, max($innerStart, $innerEnd), $html, $textIndex);
            $contentEnd = self::assignTextRanges($node->content ?? [], $innerStart, max($innerStart, $innerEnd), $html, $textIndex);
            if ($node->sourceStart < 0) {
                $cursor = max($cursor, $childEnd, $contentEnd);
            }
        }

        return $cursor;
    }

    private static function textStart(string $html, int $cursor, int $end, string $value): int
    {
        $starts = [];
        $at = $cursor;
        while ($at < $end && preg_match('~' . self::MARKUP_TOKEN . '~Ais', $html, $match, 0, $at) === 1) {
            $at += strlen($match[0]);
            $starts[] = $at;
        }
        // The last one mostly fits, and each try decodes the rest.
        for ($i = count($starts) - 1; $i >= 0; $i--) {
            if (self::sourceTextValue(substr($html, $starts[$i], $end - $starts[$i])) === $value) {
                return $starts[$i];
            }
        }

        return $cursor;
    }

    private static function headWhitespaceEnd(string $html, int $start, int $limit, string $value): int
    {
        $decoded = '';
        $at = $start;
        $length = strlen($value);
        $seen = 0;
        while ($at < $limit && $seen < $length) {
            $char = $html[$at++];
            if ($char === '&' && preg_match(self::SPACE_REFERENCE, $html, $match, 0, $at - 1) === 1) {
                $at += strlen($match[0]) - 1;
                $decoded .= HtmlParser::parse($match[0])->plain();
                $seen++;

                continue;
            }
            if ($char === "\r") {
                if ($at < $limit && $html[$at] === "\n") {
                    $at++;
                }
                $char = "\n";
            }
            if (strpbrk($char, " \t\n\f") === false) {
                break;
            }
            $decoded .= $char;
            $seen++;
        }

        return $decoded === $value ? $at : $limit;
    }

    /**
     * The HTML parser can foster a table's text before the table in DOM order. Find that text's token in input order.
     * This fallback is used only when DOM sibling positions give an empty or reversed source interval.
     *
     * @phpstan-param TextIndex|null $textIndex
     *
     * @param-out TextIndex $textIndex
     *
     * @param string $html
     * @param string $text
     * @param int $after
     * @param array<mixed>|null $textIndex
     *
     * @return array{int, int}|null
     */
    private static function relocatedTextRange(string $html, string $text, int $after, ?array &$textIndex): ?array
    {
        $textIndex ??= self::textTokenIndex($html);
        if (isset($textIndex['byText'][$text])) {
            $entry = &$textIndex['byText'][$text];
            while (isset($entry['ranges'][$entry['next']])) {
                [$at, $end] = $entry['ranges'][$entry['next']++];
                if ($at >= $after) {
                    return [$at, $end];
                }
            }
        }

        return self::mergedTextRange($text, $after, $textIndex['all']);
    }

    /**
     * @param string $html
     * @param bool $formatting
     * @param array<int, true>|null $rawStarts
     *
     * @return TextIndex
     */
    public static function textTokenIndex(string $html, bool $formatting = false, ?array $rawStarts = null): array
    {
        if ($rawStarts === null) {
            $scan = new SourceTokenScan();
            $scan->scan($html);
            $rawStarts = $scan->rawStarts();
        }
        $groups = [];
        $all = [];
        $stack = [];
        // A bare `<` is text, including `< b` in a fostered run; only complete markup tokens change the stack.
        $pattern = '~(' . self::MARKUP_TOKEN . ')|([^<]+|<)~is';
        $at = 0;
        $markedRaw = null;
        $length = strlen($html);
        while ($at < $length) {
            $raw = $markedRaw;
            if ($raw !== null) {
                if ($raw === 'plaintext') {
                    break;
                }
                $closer = '~</' . preg_quote($raw, '~') . self::RAW_CLOSER_TAIL . '~i';
                if (preg_match($closer, $html, $match, PREG_OFFSET_CAPTURE, $at) !== 1) {
                    break;
                }
                $at = $match[0][1] + strlen($match[0][0]);
                self::textTagStack($match[0][0], $stack);
                $markedRaw = null;

                continue;
            }
            if (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $at) !== 1) {
                break;
            }
            [$token, $offset] = $match[0];
            $at = $offset + strlen($token);
            if ($match[1][1] >= 0) {
                self::textTagStack($token, $stack, false);
                if (isset($rawStarts[$offset])) {
                    $markedRaw = strtolower(substr($token, 1, strcspn($token, " \t\n\f\r/>", 1)));
                }

                continue;
            }
            if (!self::fosterableText($stack, $formatting)) {
                continue;
            }
            $decoded = self::sourceTextValue($token);
            $groups[$decoded][] = [$offset, $at];
            $all[] = [$offset, $at, $decoded];
        }
        $byText = [];
        foreach ($groups as $value => $ranges) {
            $byText[$value] = ['ranges' => $ranges, 'next' => 0];
        }

        return ['byText' => $byText, 'all' => ['ranges' => $all, 'next' => 0]];
    }

    private static function sourceTextValue(string $raw): string
    {
        $normalized = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", "\u{FFFD}"], $raw);

        // The HTML parser, unlike html_entity_decode, also accepts semicolonless character references.
        return str_contains($normalized, '&') ? HtmlParser::parse($normalized)->plain() : $normalized;
    }

    /**
     * A table can move only its own text out. Content of a cell, caption, script or other child stays there; a nested
     * table inside a cell can still move its own text.
     *
     * @param array<string> $stack
     * @param bool $formatting
     */
    private static function fosterableText(array $stack, bool $formatting = false): bool
    {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i] !== 'table') {
                continue;
            }
            foreach (array_slice($stack, $i + 1) as $inside) {
                if (
                    !in_array($inside, ['tbody', 'thead', 'tfoot', 'tr'], true)
                    && !($formatting && isset(HtmlTagSets::FORMATTING[$inside]))
                ) {
                    return false;
                }
            }

            return true;
        }

        return true;
    }

    /**
     * Track elements whose text stays inside a table instead of being foster-parented before it.
     *
     * @param string $token
     * @param array<string> $stack
     * @param bool $trustStackRaw
     */
    private static function textTagStack(string $token, array &$stack, bool $trustStackRaw = true): void
    {
        $raw = $trustStackRaw ? self::rawTextTag($stack) : null;
        if ($raw !== null) {
            if ($raw !== 'plaintext' && preg_match('~^</' . preg_quote($raw, '~') . '(?=[\s/>])~i', $token) === 1) {
                array_pop($stack);
            }

            return;
        }
        if (preg_match('~^</\s*([A-Za-z][A-Za-z0-9:-]*)~', $token, $name) === 1) {
            $tag = strtolower($name[1]);
            for ($i = count($stack) - 1; $i >= 0; $i--) {
                if ($stack[$i] === $tag) {
                    $stack = array_slice($stack, 0, $i);

                    break;
                }
            }

            return;
        }
        if (preg_match('~^<([A-Za-z][A-Za-z0-9:-]*)~', $token, $name) !== 1) {
            return;
        }
        $tag = strtolower($name[1]);
        self::implicitTableClose($tag, $stack);
        $foreign = $tag === 'svg' || $tag === 'math' || in_array('svg', $stack, true) || in_array('math', $stack, true);
        $selfClosed = $foreign && preg_match('~/\s*>$~', $token) === 1;
        if (!isset(VoidElements::ALL[$tag]) && !$selfClosed) {
            $stack[] = $tag;
        }
    }

    /**
     * @param array<string> $stack
     */
    private static function rawTextTag(array $stack): ?string
    {
        $last = $stack === [] ? null : $stack[array_key_last($stack)];

        return in_array($last, ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext'], true)
            ? $last : null;
    }

    /**
     * Table row and cell openers implicitly close an earlier row or cell before the new content starts.
     *
     * @param string $tag
     * @param array<string> $stack
     */
    private static function implicitTableClose(string $tag, array &$stack): void
    {
        if (!in_array($tag, ['tr', 'td', 'th', 'tbody', 'thead', 'tfoot'], true)) {
            return;
        }
        $table = array_search('table', array_reverse($stack, true), true);
        if ($table === false) {
            return;
        }
        for ($i = count($stack) - 1; $i > $table; $i--) {
            if (
                in_array($tag, ['tbody', 'thead', 'tfoot'], true)
                || ($tag === 'tr' && $stack[$i] === 'tr')
                || (in_array($tag, ['td', 'th'], true) && in_array($stack[$i], ['td', 'th'], true))
            ) {
                $stack = array_slice($stack, 0, $i);

                return;
            }
        }
    }

    /**
     * Foster parenting can combine text from several positions inside one table into one DOM text node. The parser
     * keeps their text in source order, so match successive text pieces while skipping unrelated element content.
     *
     * @param string $text
     * @param int $after
     * @param array{ranges: list<array{int, int, string}>, next: int} $entry
     *
     * @return array{int, int}|null
     */
    public static function mergedTextRange(string $text, int $after, array &$entry): ?array
    {
        $start = null;
        $end = null;
        $rest = $text;
        foreach ($entry['ranges'] as $index => [$at, $finish, $part]) {
            if ($index < $entry['next'] || $at < $after || $part === '' || !str_starts_with($rest, $part)) {
                continue;
            }
            $start ??= $at;
            $end = $finish;
            $rest = substr($rest, strlen($part));
            if ($rest === '') {
                $entry['next'] = $index + 1;

                return [$start, $end];
            }
        }

        return null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<string, int> $positions
     * @param array<string, array<int>> $tokens
     * @param \MarkupCarve\Carve\Import\SourceAnchorMatches $anchors
     * @param \MarkupCarve\Carve\Import\SourceMarks|null $marks
     */
    private static function assignNodes(
        array $nodes,
        array &$positions,
        array $tokens,
        SourceAnchorMatches $anchors,
        ?SourceMarks $marks,
    ): void {
        foreach ($nodes as $node) {
            $tag = $node->tag();
            if ($node->foreign) {
                // The scan has names in lower case; the parser spells some SVG names `foreignObject`.
                $tag = strtolower($tag);
            }
            if ($marks !== null && $marks->covers($tag)) {
                $marks->assign($node, $anchors);
            } elseif (isset($tokens[$tag][4 * ($positions[$tag] ?? 0)])) {
                $at = 4 * ($positions[$tag] ?? 0);
                $node->sourceStart = $tokens[$tag][$at];
                $node->contentStart = $tokens[$tag][$at + 1];
                $node->sourceEnd = $tokens[$tag][$at + 2];
                $node->sourceCloseStart = $tokens[$tag][$at + 3];
                $positions[$tag] = ($positions[$tag] ?? 0) + 1;
                if (isset(HtmlTagSets::FORMATTING[$tag])) {
                    $anchors->remember($node);
                }
            } elseif (isset(HtmlTagSets::FORMATTING[$tag]) && $node->attrs !== []) {
                $anchors->noteClone($node);
            }
            if ($node->children !== []) {
                self::assignNodes($node->children, $positions, $tokens, $anchors, $marks);
            }
            if ($node->content !== null) {
                self::assignNodes($node->content, $positions, $tokens, $anchors, $marks);
            }
        }
    }

    /**
     * The HTML parser's sibling order decides an implicit close. An explicit closer found after the next sibling is
     * outside that element even when the source token stack paired it with the opener.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param int $limit
     * @param \MarkupCarve\Carve\Import\TextPopEnds $popEnds
     */
    private static function bound(array $nodes, int $limit, TextPopEnds $popEnds): int
    {
        $next = $limit;
        $first = PHP_INT_MAX;
        for ($i = count($nodes) - 1; $i >= 0; $i--) {
            $node = $nodes[$i];
            if ($node->sourceStart >= 0 && $next >= $node->contentStart) {
                $node->sourceEnd = min($node->sourceEnd, $next);
                $node->sourceCloseStart = min($node->sourceCloseStart, $next);
                $next = min($next, $node->sourceStart);
            }
            $childLimit = $limit;
            if (
                $node->contentStart >= 0 && $node->sourceCloseStart >= $node->contentStart
                && $node->name !== 'html' && $node->name !== 'body'
            ) {
                $childLimit = min($limit, $node->sourceCloseStart);
            }
            $childFirst = self::bound($node->children, $childLimit, $popEnds);
            $contentFirst = self::bound($node->content ?? [], $childLimit, $popEnds);
            $popEnds->end($node);
            $sourceFirst = $node->sourceStart >= 0 ? $node->sourceStart : PHP_INT_MAX;
            $first = min($first, $sourceFirst, $childFirst, $contentFirst);
            $next = min($next, $sourceFirst, $childFirst, $contentFirst);
        }

        return $first;
    }
}
