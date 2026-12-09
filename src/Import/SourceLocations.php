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
    private const MARKUP_TOKEN = '<!--.*?-->|<!doctype[^>]*>|<\/?[A-Za-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>';

    /**
     * A source run that does not pop a head or colgroup: whitespace, a character reference to whitespace, or a tag,
     * comment, bogus comment or doctype token. A comment or tag that the end of the input cuts off counts too: the
     * tokenizer keeps such a comment and drops such a tag.
     *
     * @var string
     */
    private const INSIDE_POPPABLE = '[ \t\n\f\r]+'
        . '|&(?:#0*(?:9|1[02]|32)(?![0-9]);?|#[xX]0*(?:9|[aAcC]|20)(?![0-9a-fA-F]);?|(?-i:Tab;|NewLine;))|'
        . self::MARKUP_TOKEN . '|<!--(?:-?>|.*?(?:--!?>|\z))|<[!?][^>]*(?:>|\z)|<\/>'
        . '|<\/?[A-Za-z](?:[^>"\']|"[^"]*(?:"|\z)|\'[^\']*(?:\'|\z))*\z';

    /**
     * Start tags the HTML parser handles without popping a head or colgroup.
     *
     * @var array<string, array<string>>
     */
    private const KEEPS_POPPABLE = [
        'head' => [
            'base', 'basefont', 'bgsound', 'link', 'meta', 'title', 'noscript', 'noframes', 'style', 'script',
            'template', 'head', 'html',
        ],
        'colgroup' => ['col', 'template', 'html'],
    ];

    /**
     * HTML void elements have no closing token.
     *
     * @var array<string, true>
     */
    private const VOID = [
        'area' => true,
        'base' => true,
        'basefont' => true,
        'bgsound' => true,
        'br' => true,
        'col' => true,
        'embed' => true,
        'frame' => true,
        'hr' => true,
        'img' => true,
        'input' => true,
        'keygen' => true,
        'link' => true,
        'meta' => true,
        'param' => true,
        'source' => true,
        'track' => true,
        'wbr' => true,
    ];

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
                if (in_array($tag, ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext'], true)) {
                    $raw = $tag;
                }
            } elseif (stripos($source, '<!doctype') === 0) {
                $tag = '#doctype';
            } elseif (str_starts_with($source, '<!--')) {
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
                $active[$nextId++] = true;
            }
        }
        $positions = [];
        $anchors = new SourceAnchorMatches();
        self::assignNodes($root->children, $positions, $tokens, $anchors);
        self::bound($root->children, strlen($html), $html);
        $textIndex = null;
        self::assignTextRanges($root->children, 0, strlen($html), $html, $textIndex);
        $anchors->matchClones();
        $anchors->clearAnchors();

        return $anchors;
    }

    /**
     * The HTML parser inserts whitespace into a head or colgroup and pops it at the first other character, so the
     * element ends where that character starts (C2-M-081, the end rule of carve-rs#5523). Whitespace, whitespace
     * character references, markup tokens it keeps and child elements stay inside the element.
     */
    private static function endTextPopped(HtmlNode $node, string $html): void
    {
        $children = array_values(array_filter($node->children, static fn (HtmlNode $child): bool => $child->sourceStart >= 0));
        $next = 0;
        $at = $node->contentStart;
        while ($at < $node->sourceCloseStart) {
            if (isset($children[$next]) && $at >= $children[$next]->sourceStart) {
                $child = $children[$next++];
                // An HTML parser without HTML5 tree construction may nest an element the head or colgroup cannot hold.
                if ($child->isElement() && !in_array($child->name, self::KEEPS_POPPABLE[$node->name] ?? [], true)) {
                    $at = $child->sourceStart;

                    break;
                }
                $at = max($at, $child->sourceEnd);

                continue;
            }
            if (
                preg_match('~' . self::INSIDE_POPPABLE . '~Ais', $html, $match, 0, $at) !== 1
                || self::tagPops($node->tag(), $match[0])
            ) {
                break;
            }
            $at += strlen($match[0]);
        }
        if ($at < $node->sourceCloseStart) {
            $node->sourceEnd = $at;
            $node->sourceCloseStart = $at;
        }
    }

    private static function tagPops(string $element, string $token): bool
    {
        if (!str_ends_with($token, '>') || preg_match('~^<(/?)([A-Za-z][A-Za-z0-9:-]*)~', $token, $name) !== 1) {
            return false;
        }
        $tag = strtolower($name[2]);
        if ($name[1] === '/') {
            return $element === 'head' ? in_array($tag, ['body', 'html', 'br'], true) : !in_array($tag, ['col', 'template'], true);
        }

        return !in_array($tag, self::KEEPS_POPPABLE[$element] ?? [], true);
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
                $node->sourceStart = $range[0] ?? $cursor;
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
        if (!isset(self::VOID[$tag]) && !$selfClosed) {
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

        return $tag[0] === '#' || isset(self::VOID[$tag]) || $foreignSelfClosing;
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
     * @param string $html
     */
    private static function bound(array $nodes, int $limit, string $html): int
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
            $childFirst = self::bound($node->children, $childLimit, $html);
            $contentFirst = self::bound($node->content ?? [], $childLimit, $html);
            if ($node->contentStart >= 0 && !$node->foreign && ($node->isElement('head') || $node->isElement('colgroup'))) {
                self::endTextPopped($node, $html);
            }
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
     * @param array<int, true> $active
     * @param array<string, array<int>> $tokens
     */
    private static function close(string $tag, int $start, int $end, array &$open, array &$byTag, array &$active, array &$tokens): void
    {
        while (isset($byTag[$tag]) && $byTag[$tag] !== []) {
            [$id, $index] = $byTag[$tag][array_key_last($byTag[$tag])];
            array_pop($byTag[$tag]);
            if (!isset($active[$id])) {
                continue;
            }
            $tokens[$tag][4 * $index + 2] = $end;
            $tokens[$tag][4 * $index + 3] = $start;
            while ($open !== []) {
                [, $popped] = array_pop($open);
                unset($active[$popped]);
                if ($popped === $id) {
                    break;
                }
            }

            return;
        }
    }
}
