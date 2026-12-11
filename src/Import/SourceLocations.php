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
    public const MARKUP_TOKEN = '<!--.*?-->|<!doctype[^>]*>|<![^>]*>|<\?[^>]*>|<\/\s*>|<\/?[A-Za-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>';

    public static function assign(string $html, HtmlNode $root): SourceAnchorMatches
    {
        // Start, opening end, whole-element end and closing start packed per tag.
        $tokens = [];
        $open = [];
        $byTag = [];
        $active = [];
        $nextId = 0;
        $inputEnd = strlen($html);
        $raw = null;
        $at = 0;
        while (preg_match('~' . self::MARKUP_TOKEN . '~is', $html, $match, PREG_OFFSET_CAPTURE, $at) === 1) {
            [$source, $offset] = $match[0];
            $at = $offset + strlen($source);
            if (self::consumesRaw($raw, $source)) {
                continue;
            }
            if (preg_match('/^<([A-Za-z][A-Za-z0-9:-]*)\b/', $source, $name) === 1) {
                $tag = strtolower($name[1]);
                if ($tag === 'head' && self::openHas($open, $active, 'table') && !self::openHas($open, $active, 'template')) {
                    continue;
                }
                if (self::breaksForeign($tag)) {
                    self::closeForeign($offset, $open, $active, $tokens);
                }
                if (
                    !self::openHas($open, $active, 'svg') && !self::openHas($open, $active, 'math')
                    && in_array($tag, ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext'], true)
                ) {
                    $raw = $tag;
                }
            } elseif (stripos($source, '<!doctype') === 0) {
                $tag = '#doctype';
            } elseif (str_starts_with($source, '<!') || str_starts_with($source, '<?') || preg_match('/^<\/\s*>/', $source) === 1) {
                $tag = '#comment';
            } elseif (preg_match('/^<\/\s*([A-Za-z][A-Za-z0-9:-]*)\b/', $source, $name) === 1) {
                self::close(strtolower($name[1]), $offset, $at, $open, $byTag, $active, $tokens);

                continue;
            } else {
                continue;
            }
            $index = intdiv(count($tokens[$tag] ?? []), 4);
            $tokens[$tag][] = $offset;
            $tokens[$tag][] = $at;
            $selfClosed = self::isSelfClosed($tag, $source);
            $implicitEnd = $selfClosed ? $at : $inputEnd;
            $tokens[$tag][] = $implicitEnd;
            $tokens[$tag][] = $implicitEnd;
            if (!$selfClosed) {
                $open[] = [$tag, $nextId];
                $byTag[$tag][] = [$nextId, $index];
                $active[$nextId++] = [$tag, $index];
            }
        }
        $positions = [];
        $anchors = new SourceAnchorMatches();
        self::assignNodes($root->children, $positions, $tokens, $anchors);
        self::bound($root->children, strlen($html), new TextPopEnds($html));
        $textIndex = null;
        self::assignTextRanges($root->children, 0, strlen($html), $html, $textIndex);
        $anchors->matchClones();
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
        $original = $cursor;
        while ($cursor < $end && preg_match('~' . self::MARKUP_TOKEN . '~Ais', $html, $match, 0, $cursor) === 1) {
            $candidate = $cursor + strlen($match[0]);
            if (self::sourceTextValue(substr($html, $candidate, $end - $candidate)) === $value) {
                return $candidate;
            }
            $cursor = $candidate;
        }

        return $original;
    }

    /**
     * Whether an open token of this kind remains active.
     *
     * @param array<array{string, int}> $open
     * @param array<int, array{string, int}> $active
     * @param string $tag
     */
    private static function openHas(array $open, array $active, string $tag): bool
    {
        foreach ($open as [, $id]) {
            if (($active[$id][0] ?? null) === $tag) {
                return true;
            }
        }

        return false;
    }

    private static function breaksForeign(string $tag): bool
    {
        return in_array($tag, ['head', 'body', 'html', 'p', 'div', 'table', 'ul', 'ol', 'li', 'br', 'section', 'article'], true);
    }

    /**
     * Close foreign content when an HTML start tag leaves its insertion mode.
     *
     * @param int $offset
     * @param array<array{string, int}> $open
     * @param array<int, array{string, int}> $active
     * @param array<string, array<int>> $tokens
     */
    private static function closeForeign(int $offset, array &$open, array &$active, array &$tokens): void
    {
        for ($i = count($open) - 1; $i >= 0; $i--) {
            [, $id] = $open[$i];
            $tag = $active[$id][0] ?? null;
            if (in_array($tag, ['foreignobject', 'desc', 'title', 'annotation-xml'], true)) {
                return;
            }
            if ($tag !== 'svg' && $tag !== 'math') {
                continue;
            }
            $count = count($open);
            while ($count-- > $i) {
                $popped = $open[$count][1];
                array_pop($open);
                [$name, $index] = $active[$popped];
                $tokens[$name][4 * $index + 2] = $offset;
                $tokens[$name][4 * $index + 3] = $offset;
                unset($active[$popped]);
            }

            return;
        }
    }

    private static function headWhitespaceEnd(string $html, int $start, int $limit, string $value): int
    {
        $decoded = '';
        $at = $start;
        $length = strlen($value);
        $seen = 0;
        while ($at < $limit && $seen < $length) {
            $char = $html[$at++];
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
     * @return TextIndex
     */
    private static function textTokenIndex(string $html): array
    {
        $groups = [];
        $all = [];
        $stack = [];
        // A bare `<` is text, including `< b` in a fostered run; only complete markup tokens change the stack.
        preg_match_all('~(' . self::MARKUP_TOKEN . ')|([^<]+|<)~is', $html, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as $at => [$token]) {
            if ($matches[1][$at][1] >= 0) {
                self::textTagStack($token, $stack);

                continue;
            }
            if (self::rawTextTag($stack) !== null || !self::fosterableText($stack)) {
                continue;
            }
            $at = $matches[2][$at][1];
            $decoded = self::sourceTextValue($token);
            $groups[$decoded][] = [$at, $at + strlen($token)];
            $all[] = [$at, $at + strlen($token), $decoded];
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
     */
    private static function fosterableText(array $stack): bool
    {
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i] !== 'table') {
                continue;
            }
            foreach (array_slice($stack, $i + 1) as $inside) {
                if (!in_array($inside, ['tbody', 'thead', 'tfoot', 'tr'], true)) {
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
     */
    private static function textTagStack(string $token, array &$stack): void
    {
        $raw = self::rawTextTag($stack);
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
    private static function mergedTextRange(string $text, int $after, array &$entry): ?array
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
     */
    private static function assignNodes(array $nodes, array &$positions, array $tokens, SourceAnchorMatches $anchors): void
    {
        foreach ($nodes as $node) {
            $tag = $node->tag();
            $at = $positions[$tag] ?? 0;
            if (isset($tokens[$tag][4 * $at])) {
                $node->sourceStart = $tokens[$tag][4 * $at];
                $node->contentStart = $tokens[$tag][4 * $at + 1];
                $node->sourceEnd = $tokens[$tag][4 * $at + 2];
                $node->sourceCloseStart = $tokens[$tag][4 * $at + 3];
                $positions[$tag] = $at + 1;
                if ($tag === 'a') {
                    $anchors->remember($node);
                }
            } elseif ($tag === 'a' && $node->attrs !== []) {
                $anchors->noteClone($node);
            }
            if ($node->children !== []) {
                self::assignNodes($node->children, $positions, $tokens, $anchors);
            }
            if ($node->content !== null) {
                self::assignNodes($node->content, $positions, $tokens, $anchors);
            }
        }
    }

    private static function isSelfClosed(string $tag, string $source): bool
    {
        // SVG and MathML root tags accept a self-closing slash; HTML non-void tags do not.
        $foreignSelfClosing = in_array($tag, ['svg', 'math'], true) && preg_match('/\/\s*>$/', $source) === 1;

        return $tag[0] === '#' || isset(VoidElements::ALL[$tag]) || $foreignSelfClosing;
    }

    private static function rawCloses(string $tag, string $source): bool
    {
        // HTML treats every apparent tag after a plaintext opener as text, including </plaintext>.
        return $tag !== 'plaintext' && preg_match('/^<\/\s*' . preg_quote($tag, '/') . '(?=[\s\/>])[^>]*>$/i', $source) === 1;
    }

    private static function consumesRaw(?string &$raw, string $source): bool
    {
        if ($raw === null) {
            return false;
        }
        if (self::rawCloses($raw, $source)) {
            $raw = null;

            return false;
        }

        return true;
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
            $childLimit = $node->contentStart >= 0 && $node->sourceCloseStart >= $node->contentStart
                ? min($limit, $node->sourceCloseStart) : $limit;
            $childFirst = self::bound($node->children, $childLimit, $popEnds);
            $contentFirst = self::bound($node->content ?? [], $childLimit, $popEnds);
            $popEnds->end($node);
            $sourceFirst = $node->sourceStart >= 0 ? $node->sourceStart : PHP_INT_MAX;
            $first = min($first, $sourceFirst, $childFirst, $contentFirst);
            $next = min($next, $sourceFirst, $childFirst, $contentFirst);
        }

        return $first;
    }

    /**
     * @param string $tag
     * @param int $start
     * @param int $end
     * @param array<array{string, int}> $open
     * @param array<string, array<array{int, int}>> $byTag
     * @param array<int, array{string, int}> $active
     * @param array<string, array<int>> $tokens
     */
    private static function close(string $tag, int $start, int $end, array &$open, array &$byTag, array &$active, array &$tokens): void
    {
        while (isset($byTag[$tag]) && $byTag[$tag] !== []) {
            [$id, $index] = $byTag[$tag][array_key_last($byTag[$tag])];
            if (!isset($active[$id])) {
                array_pop($byTag[$tag]);

                continue;
            }
            for ($i = count($open) - 1; $i >= 0; $i--) {
                if ($open[$i][1] === $id) {
                    break;
                }
                if (($active[$open[$i][1]][0] ?? null) === 'template') {
                    return;
                }
            }
            array_pop($byTag[$tag]);
            $tokens[$tag][4 * $index + 2] = $end;
            $tokens[$tag][4 * $index + 3] = $start;
            while ($open !== []) {
                [, $popped] = array_pop($open);
                if ($popped !== $id && isset($active[$popped])) {
                    [$poppedTag, $poppedIndex] = $active[$popped];
                    $tokens[$poppedTag][4 * $poppedIndex + 2] = $start;
                    $tokens[$poppedTag][4 * $poppedIndex + 3] = $start;
                }
                unset($active[$popped]);
                if ($popped === $id) {
                    break;
                }
            }

            return;
        }
    }
}
