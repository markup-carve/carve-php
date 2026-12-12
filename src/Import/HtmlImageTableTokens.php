<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Dom\HTMLDocument;

/**
 * Repairs PHP HTMLDocument's dropped image tokens in table insertion contexts.
 * Token boundaries keep attributes and comments opaque; a same-length spelling keeps source offsets stable.
 *
 * @internal
 */
final class HtmlImageTableTokens
{
    /**
     * A quoted value can contain `>`; an unquoted value can contain quote characters.
     *
     * @var string
     */
    private const TAG_PATTERN = '~\G<(\/?)([a-z][a-z0-9:-]*)'
        . '(?:(?:[ \t\n\f\r]+|/|(?<=["\']))(?:=+[^ \t\n\f\r=>]*|[^ \t\n\f\r=>]+|(?<=/))'
        . '(?:[ \t\n\f\r]*=[ \t\n\f\r]*(?:"[^"]*"|\'[^\']*\'|[^ \t\n\f\r>]*))?)*'
        . '[ \t\n\f\r]*\/?[ \t\n\f\r]*>~i';

    /**
     * @var string
     */
    private const ATTRIBUTE_PATTERN = '~\G(?:[ \t\n\f\r]+|/|(?<=["\']))'
        . '(?:=+[^ \t\n\f\r=>]*|[^ \t\n\f\r=>]+|(?<=/))'
        . '(?:[ \t\n\f\r]*=[ \t\n\f\r]*(?:"[^"]*"|\'[^\']*\'|[^ \t\n\f\r>]*))?~i';

    /**
     * @var array<string>
     */
    private const VOID_TAGS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta',
        'param', 'source', 'track', 'wbr', 'image',
    ];

    /**
     * @var array<string>
     */
    private const RAW_TAGS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /**
     * @var list<string>
     */
    private const MATH_TEXT_INTEGRATION = ['mi', 'mo', 'mn', 'ms', 'mtext'];

    /**
     * @var list<string>
     */
    private array $stack = [];

    /**
     * @var array<string, int>
     */
    private array $tagCounts = [];

    /**
     * @var array<string, list<int>>
     */
    private array $tagPositions = [];

    private int $tableCount = 0;

    private int $foreignCount = 0;

    /**
     * @var list<string>
     */
    private array $foreignNamespaces = [];

    private int $integrationCount = 0;

    /**
     * @var list<int>
     */
    private array $integrationPositions = [];

    /**
     * @var list<int>
     */
    private array $mathExceptionPositions = [];

    /**
     * @var list<int>
     */
    private array $candidatePositions = [];

    public function forLocations(string $html, bool $legacyParser): string
    {
        return $legacyParser || !HtmlParser::html5() ? $html : $this->normalize($html);
    }

    public function normalize(string $html): string
    {
        $this->stack = [];
        $this->tagCounts = [];
        $this->tagPositions = [];
        $this->tableCount = 0;
        $this->foreignCount = 0;
        $this->foreignNamespaces = [];
        $this->integrationCount = 0;
        $this->integrationPositions = [];
        $this->mathExceptionPositions = [];
        $this->candidatePositions = [];
        if (stripos($html, '<image') === false) {
            return $html;
        }

        $out = '';
        $copied = 0;
        $length = strlen($html);
        $offset = 0;
        while ($offset < $length) {
            $lt = strpos($html, '<', $offset);
            if ($lt === false) {
                break;
            }
            $declarationEnd = $this->declarationEnd($html, $lt);
            if ($declarationEnd !== null) {
                $offset = $declarationEnd;

                continue;
            }
            $match = $this->tagAt($html, $lt);
            if ($match === null) {
                $offset = $lt + 1;

                continue;
            }
            $tag = strtolower($match[2]);
            $end = $lt + strlen($match[0]);
            $this->interruptTableSelect($tag);
            if ($match[1] === '/') {
                if ($this->inForeign() && in_array($tag, ['p', 'br'], true)) {
                    $this->breakOutOfForeign($tag, $match[0]);
                }
                $this->close($tag);
            } else {
                $this->breakOutOfForeign($tag, $match[0]);
                $htmlContext = !$this->inForeign();
                $this->prepareStartTag($tag, $htmlContext);
                if ($tag === 'image' && $this->inTable() && !$this->inForeign() && !isset($this->tagCounts['select'])) {
                    $out .= substr($html, $copied, $lt - $copied) . '<img  ';
                    $copied = $lt + 6;
                    $this->candidatePositions[] = $lt;
                }
                $foreignTag = $this->inForeign() || $tag === 'svg' || $tag === 'math' || $this->mathTextException($tag);
                $void = in_array($tag, self::VOID_TAGS, true) && !($tag === 'image' && $foreignTag);
                if (!$void && !($foreignTag && $this->selfClosingForeign($match[0], $tag))) {
                    $this->push($tag, $match[0]);
                }
                if ($tag === 'plaintext' && $htmlContext) {
                    break;
                }
                if (in_array($tag, self::RAW_TAGS, true) && $htmlContext) {
                    $offset = $this->rawClose($html, $tag, $end);

                    continue;
                }
            }
            $offset = $end;
        }

        if ($out === '') {
            return $html;
        }
        $normalized = $out . substr($html, $copied);
        if (
            HtmlParser::html5() && (stripos($html, '<svg') !== false || stripos($html, '<math') !== false)
            && $this->foreignImageCount($normalized) < $this->foreignImageCount($html)
        ) {
            return $this->preserveForeignImages($html, $normalized);
        }

        return $normalized;
    }

    private function foreignImageCount(string $html): int
    {
        if (HtmlParser::isDocument($html)) {
            $root = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        } else {
            $document = HTMLDocument::createEmpty();
            $root = $document->createElement('body');
            $root->innerHTML = $html;
        }
        $count = 0;
        foreach ($root->getElementsByTagName('image') as $image) {
            if ($image->namespaceURI !== 'http://www.w3.org/1999/xhtml') {
                ++$count;
            }
        }

        return $count;
    }

    private function preserveForeignImages(string $html, string $normalized): string
    {
        $annotated = '';
        $copied = 0;
        foreach ($this->candidatePositions as $index => $position) {
            $annotated .= substr($html, $copied, $position + 6 - $copied)
                . ' data-carve-image-token="' . $index . '"';
            $copied = $position + 6;
        }
        $annotated .= substr($html, $copied);
        if (HtmlParser::isDocument($annotated)) {
            $root = HTMLDocument::createFromString($annotated, LIBXML_NOERROR);
        } else {
            $document = HTMLDocument::createEmpty();
            $root = $document->createElement('body');
            $root->innerHTML = $annotated;
        }
        $unsafe = [];
        foreach ($root->getElementsByTagName('image') as $image) {
            if ($image->namespaceURI !== 'http://www.w3.org/1999/xhtml') {
                $marker = $image->getAttribute('data-carve-image-token');
                if (ctype_digit($marker)) {
                    $unsafe[(int)$marker] = true;
                }
            }
        }
        $safe = '';
        $copied = 0;
        foreach ($this->candidatePositions as $index => $position) {
            if (!isset($unsafe[$index])) {
                continue;
            }
            $safe .= substr($normalized, $copied, $position - $copied) . substr($html, $position, 6);
            $copied = $position + 6;
        }
        $safe .= substr($normalized, $copied);

        return $this->foreignImageCount($safe) < $this->foreignImageCount($html) ? $html : $safe;
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function tagAt(string $html, int $offset): ?array
    {
        $found = preg_match(self::TAG_PATTERN, $html, $match, 0, $offset);
        if ($found === 1) {
            return [$match[0], $match[1], $match[2]];
        }

        return preg_last_error() === PREG_NO_ERROR ? null : $this->longTagAt($html, $offset);
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function longTagAt(string $html, int $offset): ?array
    {
        if (preg_match('~\G<(\/?)([a-z][a-z0-9:-]*)~i', $html, $start, 0, $offset) !== 1) {
            return null;
        }
        $cursor = $offset + strlen($start[0]);
        $length = strlen($html);
        while ($cursor < $length) {
            if (preg_match('~\G[ \t\n\f\r]*\/?[ \t\n\f\r]*>~', $html, $end, 0, $cursor) === 1) {
                $cursor += strlen($end[0]);

                return [substr($html, $offset, $cursor - $offset), $start[1], $start[2]];
            }
            if (preg_match(self::ATTRIBUTE_PATTERN, $html, $attribute, 0, $cursor) !== 1 || $attribute[0] === '') {
                return null;
            }
            $cursor += strlen($attribute[0]);
        }

        return null;
    }

    private function close(string $tag): void
    {
        if ($this->inForeign() && in_array($tag, ['tr', 'tbody', 'thead', 'tfoot'], true)) {
            $this->closeFosteredSection($tag);

            return;
        }
        if (in_array($tag, ['tbody', 'thead', 'tfoot'], true) && !isset($this->tagCounts[$tag])) {
            $this->closeFosteredSection($tag);

            return;
        }
        if (!isset($this->tagCounts[$tag])) {
            return;
        }
        $target = $this->lastPosition($tag);
        $table = $this->lastPosition('table');
        if ($table !== null && $target !== null && $target < $table && !in_array($tag, ['table', 'foreignobject', 'svg', 'math'], true)) {
            return;
        }
        if ($target !== null && $this->blockedCloseByTable($tag, $target)) {
            return;
        }
        for ($i = count($this->stack) - 1; $i >= 0; --$i) {
            if ($tag === 'math' && $i < count($this->stack) - 1 && in_array($i, $this->integrationPositions, true)) {
                return;
            }
            if ($this->stack[$i] === 'table' && !in_array($tag, ['table', 'foreignobject', 'svg', 'math'], true)) {
                return;
            }
            if (
                $this->foreignCount > 0 && !in_array($tag, ['template', 'table', 'td', 'th', 'caption'], true)
                && in_array($this->stack[$i], ['svg', 'math'], true) && $this->stack[$i] !== $tag
                && !in_array($tag, ['svg', 'math'], true)
                && !($tag === 'foreignobject' && $target !== null && in_array($target, $this->integrationPositions, true))
                && !$this->fosteredHtmlClose($tag, $target, $table)
            ) {
                return;
            }
            if ($this->stack[$i] === $tag) {
                if ($tag === 'table' && $this->templateAbove($i)) {
                    return;
                }
                $this->popThrough($i);

                return;
            }
        }
    }

    private function lastPosition(string $tag): ?int
    {
        $positions = $this->tagPositions[$tag] ?? [];

        return $positions === [] ? null : $positions[count($positions) - 1];
    }

    private function blockedCloseByTable(string $tag, int $target): bool
    {
        if ($tag === 'caption') {
            $row = $this->lastPosition('tr') ?? -1;
            $cell = max($this->lastPosition('td') ?? -1, $this->lastPosition('th') ?? -1);

            return $row > $target || $cell > $target;
        }

        return in_array($tag, ['td', 'th'], true) && ($this->lastPosition('caption') ?? -1) > $target;
    }

    private function interruptTableSelect(string $tag): void
    {
        if ($this->inForeign() || !in_array($tag, ['table', 'caption', 'tbody', 'thead', 'tfoot', 'tr', 'td', 'th'], true)) {
            return;
        }
        $select = $this->lastPosition('select');
        $table = $this->lastPosition('table');
        if ($select !== null && $table !== null && $select > $table) {
            $this->popThrough($select);
        }
    }

    private function closeFosteredSection(string $tag): void
    {
        for ($i = count($this->stack) - 1; $i >= 0; --$i) {
            $open = $this->stack[$i];
            if ($open === 'caption' || $open === 'template' || $open === 'table' || $open === 'colgroup') {
                return;
            }
            if ($open === 'tr' || $open === $tag) {
                $this->popThrough($i);

                return;
            }
        }
    }

    private function startRow(): void
    {
        $row = $this->lastPosition('tr');
        if ($row !== null && $this->templateAbove($row)) {
            return;
        }
        if ($this->exitForeignRow()) {
            return;
        }
        $table = $this->lastPosition('table') ?? -1;
        $cell = max($this->lastPosition('td') ?? -1, $this->lastPosition('th') ?? -1);
        if ($cell > $table) {
            $this->popThrough($cell);
        }
        $this->close('tr');
    }

    private function exitForeignRow(): bool
    {
        $root = max($this->lastPosition('svg') ?? -1, $this->lastPosition('math') ?? -1);
        $row = $this->lastPosition('tr') ?? -1;
        $integration = $this->integrationPositions === [] ? -1 : $this->integrationPositions[count($this->integrationPositions) - 1];
        if ($root < 0 || $row <= $root || $integration <= $row || $this->stack[$integration] !== 'foreignobject') {
            return false;
        }
        $this->popThrough($root);

        return true;
    }

    private function prepareStartTag(string $tag, bool $htmlContext): void
    {
        if (!$htmlContext || !$this->inTable()) {
            return;
        }
        if ($tag === 'tr') {
            $this->startRow();
        } elseif (in_array($tag, ['tbody', 'thead', 'tfoot'], true)) {
            $this->close('tr');
        } elseif (in_array($tag, ['td', 'th'], true)) {
            $this->startCell();
        }
    }

    private function startCell(): void
    {
        $table = $this->lastPosition('table') ?? -1;
        $row = $this->lastPosition('tr') ?? -1;
        $caption = $this->lastPosition('caption') ?? -1;
        $template = $this->lastPosition('template') ?? -1;
        if ($row < $table && $caption < $table && $template < $table) {
            $this->push('tr');
        }
    }

    private function fosteredHtmlClose(string $tag, ?int $target, ?int $table): bool
    {
        if ($table === null || $target === null || $target <= $table || in_array($tag, ['form', 'p', 'br'], true)) {
            return false;
        }
        foreach (['caption', 'td', 'th', 'template'] as $boundary) {
            if (($this->lastPosition($boundary) ?? -1) > $target) {
                return false;
            }
        }

        return isset(HtmlTagSets::FOREIGN_BREAKOUT[$tag])
            || isset(HtmlTagSets::PARAGRAPH_BREAKOUT[$tag])
            || str_contains($tag, '-');
    }

    private function templateAbove(int $index): bool
    {
        for ($i = count($this->stack) - 1; $i > $index; --$i) {
            if ($this->stack[$i] === 'template') {
                return true;
            }
        }

        return false;
    }

    private function inTable(): bool
    {
        return $this->tableCount > 0;
    }

    private function inForeign(): bool
    {
        if ($this->foreignCount === 0) {
            return false;
        }
        $exception = $this->mathExceptionPositions === [] ? -1 : $this->mathExceptionPositions[count($this->mathExceptionPositions) - 1];
        $root = max($this->lastPosition('svg') ?? -1, $this->lastPosition('math') ?? -1, $exception);
        $integration = $this->integrationPositions === [] ? -1 : $this->integrationPositions[count($this->integrationPositions) - 1];

        return $integration <= $root;
    }

    private function breakOutOfForeign(string $tag, string $source): void
    {
        $fontBreakout = $tag === 'font' && $this->fontBreakout($source);
        if (!$this->inForeign() || (!isset(HtmlTagSets::FOREIGN_BREAKOUT[$tag]) && !$fontBreakout)) {
            return;
        }

        while ($this->inForeign()) {
            $found = false;
            for ($i = count($this->stack) - 1; $i >= 0; --$i) {
                if ($this->stack[$i] === 'svg' || $this->stack[$i] === 'math') {
                    $this->popThrough($i);
                    $found = true;

                    break;
                }
            }
            if (!$found) {
                return;
            }
        }
    }

    private function push(string $tag, string $source = ''): void
    {
        if ($this->mathTextException($tag)) {
            $this->mathExceptionPositions[] = count($this->stack);
        }
        if ($tag === 'table') {
            ++$this->tableCount;
        }
        if ($tag === 'svg' || $tag === 'math') {
            $namespace = $this->inForeign() ? $this->foreignNamespaces[count($this->foreignNamespaces) - 1] : $tag;
            $this->foreignNamespaces[] = $namespace;
            ++$this->foreignCount;
        } elseif ($this->isIntegrationTag($tag, $source)) {
            ++$this->integrationCount;
            $this->integrationPositions[] = count($this->stack);
        }
        $this->tagPositions[$tag][] = count($this->stack);
        $this->stack[] = $tag;
        $this->tagCounts[$tag] = ($this->tagCounts[$tag] ?? 0) + 1;
    }

    private function popThrough(int $index): void
    {
        for ($size = count($this->stack); $size > $index; --$size) {
            $tag = array_pop($this->stack);
            if ($tag === null) {
                break;
            }
            array_pop($this->tagPositions[$tag]);
            if ($this->tagPositions[$tag] === []) {
                unset($this->tagPositions[$tag]);
            }
            if (--$this->tagCounts[$tag] === 0) {
                unset($this->tagCounts[$tag]);
            }
            if ($tag === 'table') {
                --$this->tableCount;
            }
            if (
                $this->mathExceptionPositions !== []
                && $this->mathExceptionPositions[count($this->mathExceptionPositions) - 1] === $size - 1
            ) {
                array_pop($this->mathExceptionPositions);
            }
            if ($tag === 'svg' || $tag === 'math') {
                --$this->foreignCount;
                array_pop($this->foreignNamespaces);
            } elseif (
                $this->integrationPositions !== []
                && $this->integrationPositions[count($this->integrationPositions) - 1] === $size - 1
            ) {
                --$this->integrationCount;
                array_pop($this->integrationPositions);
            }
        }
    }

    private function isIntegrationTag(string $tag, string $source = ''): bool
    {
        $namespace = $this->foreignNamespaces === [] ? null : $this->foreignNamespaces[count($this->foreignNamespaces) - 1];

        return ($namespace === 'svg' && in_array($tag, ['foreignobject', 'title', 'desc'], true))
            || ($namespace === 'math' && (in_array($tag, self::MATH_TEXT_INTEGRATION, true)
                || ($tag === 'annotation-xml' && $this->htmlAnnotationEncoding($source))));
    }

    private function mathTextException(string $tag): bool
    {
        if (!in_array($tag, ['mglyph', 'malignmark'], true) || $this->integrationPositions === []) {
            return false;
        }
        $position = $this->integrationPositions[count($this->integrationPositions) - 1];

        return in_array($this->stack[$position] ?? '', self::MATH_TEXT_INTEGRATION, true)
            && ($this->foreignNamespaces[count($this->foreignNamespaces) - 1] ?? null) === 'math';
    }

    private function htmlAnnotationEncoding(string $source): bool
    {
        preg_match_all(
            '~[ \t\n\f\r]+([^ \t\n\f\r=/>]+)(?:[ \t\n\f\r]*=[ \t\n\f\r]*(?:"([^"]*)"|\'([^\']*)\'|([^ \t\n\f\r>]*)))?~',
            $source,
            $attributes,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );
        foreach ($attributes as $attribute) {
            if (strtolower($attribute[1]) !== 'encoding') {
                continue;
            }
            $value = strtolower($attribute[2] ?? $attribute[3] ?? $attribute[4] ?? '');

            return in_array($value, ['text/html', 'application/xhtml+xml'], true);
        }

        return false;
    }

    private function selfClosingForeign(string $source, string $tag): bool
    {
        if (!str_ends_with($source, '/>')) {
            return false;
        }
        $beforeSlash = substr($source, 0, -2);

        return strlen($beforeSlash) === strlen($tag) + 1
            || preg_match('/[ \t\n\f\r"\']$/', $beforeSlash) === 1;
    }

    private function fontBreakout(string $source): bool
    {
        $pattern = '/(?:[ \t\n\f\r]+|\/|(?<=["\']))([a-z][a-z0-9:-]*)'
            . '(?:[ \t\n\f\r]*=[ \t\n\f\r]*(?:"[^"]*"|\'[^\']*\'|[^ \t\n\f\r>]*))?/i';
        preg_match_all($pattern, $source, $matches);
        foreach ($matches[1] as $name) {
            if (in_array(strtolower($name), ['color', 'face', 'size'], true)) {
                return true;
            }
        }

        return false;
    }

    private function scriptClose(string $html, int $offset): int
    {
        $escaped = false;
        $doubleEscaped = false;
        $length = strlen($html);
        $pattern = '/<!--|-->|<script(?=[ \t\n\f\r\/>])|<\/script(?=[ \t\n\f\r\/>])/i';
        while (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$token, $at] = $match[0];
            $lower = strtolower($token);
            if ($lower === '<!--' && !$doubleEscaped) {
                $escaped = true;
            } elseif ($lower === '-->') {
                $escaped = false;
                $doubleEscaped = false;
            } elseif (str_starts_with($lower, '<script') && $escaped) {
                $doubleEscaped = true;
            } elseif (str_starts_with($lower, '</script')) {
                if ($doubleEscaped) {
                    $doubleEscaped = false;
                } else {
                    return $at;
                }
            }
            $offset = $at + strlen($token);
        }

        return $length;
    }

    private function commentEnd(string $html, int $start): int
    {
        if (($html[$start + 4] ?? '') === '>') {
            return $start + 5;
        }
        if (substr($html, $start + 4, 2) === '->') {
            return $start + 6;
        }
        $found = preg_match('/--!?>/', $html, $match, PREG_OFFSET_CAPTURE, $start + 4);

        return $found === 1 ? $match[0][1] + strlen($match[0][0]) : strlen($html);
    }

    private function declarationEnd(string $html, int $start): ?int
    {
        if (substr($html, $start, 4) === '<!--') {
            return $this->commentEnd($html, $start);
        }
        if ($this->inForeign() && substr($html, $start, 9) === '<![CDATA[') {
            $close = strpos($html, ']]>', $start + 9);

            return $close === false ? strlen($html) : $close + 3;
        }
        if (in_array($html[$start + 1] ?? '', ['!', '?'], true)) {
            $close = strpos($html, '>', $start + 2);

            return $close === false ? strlen($html) : $close + 1;
        }

        return null;
    }

    private function rawClose(string $html, string $tag, int $offset): int
    {
        if ($tag === 'script') {
            return $this->scriptClose($html, $offset);
        }
        $close = [];
        $found = preg_match('/<\/' . $tag . '(?=[ \t\n\f\r\/>])/i', $html, $close, PREG_OFFSET_CAPTURE, $offset);

        return $found === 1 ? $close[0][1] : strlen($html);
    }
}
