<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Source tokens and their still-open owners while an HTML input is scanned. The parsed tree remains the authority for
 * whether a token becomes a node; this scan supplies only ranges for nodes that survive tree construction.
 *
 * @internal
 */
final class SourceTokenScan
{
    /**
     * What ends a tag name.
     *
     * @var string
     */
    private const NAME_END = " \t\n\f\r/>";

    /**
     * @var string
     */
    private const TERMINAL_TOKEN = '\s+|<!--.*?-->|<!--(?:(?!-->).)*\z|<![^>]*>|<\?[^>]*>|<\/\s*>'
        . '|<\/[^A-Za-z>][^>]*(?:>|\z)|<\/(?!body(?=[\s>]))[A-Za-z][A-Za-z0-9:-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>';

    /**
     * @var array<string, array<int, int>>
     */
    private array $tokens = [];

    /**
     * @var array<string, list<array{start: int, end: int}>>
     */
    private array $detachedFormattingCloses = [];

    /**
     * @var list<array{string, int}>
     */
    private array $open = [];

    /**
     * @var array<string, list<array{int, int}>>
     */
    private array $byTag = [];

    /**
     * @var array<int, array{string, int, bool, ?string}>
     */
    private array $active = [];

    /**
     * @var array<string, int>
     */
    private array $openCounts = [];

    private int $nextId = 0;

    private ?string $raw = null;

    /**
     * @var array<int, true>
     */
    private array $rawStarts = [];

    private int $foreignCount = 0;

    private int $paragraphCount = 0;

    private string $html = '';

    private bool $fosters = false;

    private bool $impliesTableBody = false;

    private ?bool $quirks = null;

    private bool $bodyTerminalClosed = false;

    private ?int $pendingForeignCloseStart = null;

    private ?int $terminalTailStart = null;

    private ?int $nonTerminalThrough = null;

    /**
     * @return array<string, array<int, int>>
     */
    public function scan(string $html): array
    {
        $this->html = $html;
        $at = 0;
        $end = strlen($html);
        $pattern = '~' . SourceLocations::MARKUP_TOKEN . '~is';
        while (true) {
            if ($this->raw !== null) {
                if ($this->raw === 'plaintext') {
                    break;
                }
                $rawCloser = '~</' . preg_quote($this->raw, '~') . SourceLocations::RAW_CLOSER_TAIL . '~i';
                if (preg_match($rawCloser, $html, $match, PREG_OFFSET_CAPTURE, $at) !== 1) {
                    break;
                }
                $this->raw = null;
            } elseif (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $at) !== 1) {
                break;
            }
            $previous = $at;
            [$source, $offset] = $match[0];
            $at = $offset + strlen($source);
            if ($this->pendingForeignCloseStart !== null && $offset > $previous) {
                $this->pendingForeignCloseStart = null;
            }
            if (str_starts_with($source, '<![CDATA[') && !$this->isHtmlTextContext()) {
                $this->pendingForeignCloseStart = null;
                $close = strpos($html, ']]>', $offset + 9);
                $at = $close === false ? $end : $close + 3;

                continue;
            }
            $tag = $this->tag($source, $offset, $at);
            if ($this->raw !== null && $source[1] !== '/') {
                $this->rawStarts[$offset] = true;
            }
            if ($tag !== null) {
                if ($tag[0] === '#') {
                    $this->pendingForeignCloseStart = null;
                }
                $this->append($tag, $source, $offset, $at, $end);
            }
        }

        return $this->tokens;
    }

    /**
     * Whether the n-th element of a tag may not be its n-th token: the tree builder moved an element before its table,
     * gave one table a body that another table spells out, or reopened a formatting element before a later tag of its name.
     */
    public function needsMarks(HtmlNode $root): bool
    {
        return $this->fosters || ($this->impliesTableBody && isset($this->tokens['tbody'])) || $this->hasClones($root);
    }

    /**
     * Whether the tree holds more elements of a formatting tag than the input has start tags. After a single start tag
     * there is no later one to take for a clone.
     */
    private function hasClones(HtmlNode $root): bool
    {
        $left = [];
        foreach (array_intersect_key($this->tokens, HtmlTagSets::FORMATTING) as $tag => $positions) {
            if (count($positions) > 4) {
                $left[$tag] = count($positions) >> 2;
            }
        }
        $pending = $left === [] ? [] : [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->isElement() && isset($left[$node->name]) && $left[$node->name]-- === 0) {
                return true;
            }
            array_push($pending, ...$node->children, ...$node->content ?? []);
        }

        return false;
    }

    /**
     * @return array<string, list<array{start: int, end: int}>>
     */
    public function detachedFormattingCloses(): array
    {
        return $this->detachedFormattingCloses;
    }

    /**
     * @return array<int, true>
     */
    public function rawStarts(): array
    {
        return $this->rawStarts;
    }

    private function tag(string $source, int $offset, int $end): ?string
    {
        $mark = $source[1];
        if ($mark !== '/' && $mark !== '!' && $mark !== '?') {
            return $this->startTag(strtolower(substr($source, 1, strcspn($source, self::NAME_END, 1))), $source, $offset);
        }
        if ($mark === '/' && ctype_alpha($source[2])) {
            $endTag = strtolower(substr($source, 2, strcspn($source, self::NAME_END, 2)));
            if ($this->foreignCount > 0 && ($endTag === 'p' || $endTag === 'br')) {
                $this->closeForeign($endTag, $source, $offset);
            }
            if ($this->foreignCount > 0 && !$this->isHtmlTextContext() && !$this->hasOpen($endTag)) {
                $this->pendingForeignCloseStart = $offset;

                return null;
            }
            $this->pendingForeignCloseStart = null;
            if (isset(HtmlTagSets::FORMATTING[$endTag]) && !$this->hasOpen($endTag)) {
                $this->detachedFormattingCloses[$endTag][] = ['start' => $offset, 'end' => $end];
            }
            $this->closeEndTag($endTag, $offset, $end);

            return null;
        }
        if ($source === '</>') {
            return null;
        }
        if (stripos($source, '<!doctype') === 0) {
            return '#doctype';
        }

        return str_starts_with($source, '<![CDATA[') && !$this->isHtmlTextContext() ? null : '#comment';
    }

    private function startTag(string $tag, string $source, int $offset): ?string
    {
        if (isset(HtmlTagSets::TABLE_PLACED[$tag]) && !$this->placeInTable($tag, $offset)) {
            return null;
        }
        if ($this->foreignCount > 0) {
            $this->closeForeign($tag, $source, $offset);
            if ($this->foreignCount > 0) {
                $this->pendingForeignCloseStart = null;
            }
        }
        if (
            $this->paragraphCount > 0 && $this->foreignCount === 0
            && isset(HtmlTagSets::PARAGRAPH_BREAKOUT[$tag]) && !$this->hasOpen('select')
            && ($tag !== 'table' || !$this->inQuirksMode())
        ) {
            $this->closeParagraph($offset);
        }
        if ($tag === 'a' && $this->hasOpen('a') && $this->isHtmlTextContext()) {
            $this->close('a', $offset, $offset);
        }
        if (isset(HtmlTagSets::RAW_TEXT[$tag]) && $this->isHtmlTextContext()) {
            $this->raw = $tag;
        }

        return $tag;
    }

    /**
     * Close what a table tag ends. False when the tree builder ignores the tag here.
     */
    private function placeInTable(string $tag, int $offset): bool
    {
        if ($tag === 'head') {
            return !$this->hasOpen('table') || $this->hasOpen('template');
        }
        if ($this->foreignCount > 0 && !$this->isHtmlTextContext()) {
            return true;
        }
        if ($tag === 'table') {
            $this->closeNeighborTable($offset);

            return true;
        }
        if (!$this->hasOpen('table')) {
            return false;
        }
        if (!isset(HtmlTagSets::TABLE_PARENT[$tag][$this->open[array_key_last($this->open) ?? 0][0]])) {
            $this->clearToTable(HtmlTagSets::TABLE_PARENT[$tag], $offset);
        }
        if ($tag === 'tr' && $this->open[array_key_last($this->open) ?? 0][0] === 'table') {
            $this->impliesTableBody = true;
        }

        return true;
    }

    private function append(string $tag, string $source, int $start, int $end, int $inputEnd): void
    {
        $this->tokens[$tag] ??= [];
        $positions = &$this->tokens[$tag];
        $index = count($positions) >> 2;
        if (
            !$this->fosters && $this->open !== []
            && isset(HtmlTagSets::FOSTERING[$this->open[array_key_last($this->open)][0]])
        ) {
            $this->fosters = $this->isFostered($tag);
        }
        $selfClosed = $tag[0] === '#' || (isset(VoidElements::ALL[$tag]) && $this->isHtmlTextContext())
            || ((in_array($tag, ['svg', 'math'], true)
                || ($this->foreignCount > 0 && !$this->isHtmlTextContext())) && preg_match('/\/\s*>$/', $source) === 1);
        $implicitEnd = $selfClosed ? $end : $inputEnd;
        $positions[] = $start;
        $positions[] = $end;
        $positions[] = $implicitEnd;
        $positions[] = $implicitEnd;
        unset($positions);
        if ($selfClosed) {
            return;
        }
        $namespace = $this->foreignCount > 0 ? $this->foreignNamespace() : null;
        $id = $this->nextId++;
        $this->open[] = [$tag, $id];
        $this->openCounts[$tag] = ($this->openCounts[$tag] ?? 0) + 1;
        $this->byTag[$tag][] = [$id, $index];
        $this->active[$id] = [
            $tag,
            $index,
            $tag === 'annotation-xml' && $this->annotationUsesHtml($source),
            $namespace,
        ];
        if ($tag === 'svg' || $tag === 'math') {
            $this->foreignCount++;
        }
        if ($tag === 'p') {
            $this->paragraphCount++;
        }
    }

    /**
     * In quirks mode a table does not close a paragraph. The parser itself says whether the doctype selects that mode; a
     * fragment never does.
     */
    private function inQuirksMode(): bool
    {
        if ($this->quirks === null) {
            preg_match('/\A(?:[ \t\n\f\r]|<!--.*?-->)*(<!doctype[^>]*>)/is', $this->html, $doctype);
            $probe = HtmlParser::isDocument($this->html)
                ? HtmlParser::parse(($doctype[1] ?? '') . '<html><body><p><table>')->firstElement('html')?->firstElement('body') : null;
            $this->quirks = $probe?->firstElement('p')?->firstElement('table') !== null;
        }

        return $this->quirks;
    }

    private function isFostered(string $tag): bool
    {
        if ($tag[0] === '#' || isset(HtmlTagSets::TABLE_CHILD[$tag]) || isset(HtmlTagSets::TABLE_KEEPS[$tag])) {
            return false;
        }
        // A form in table context is closed at once, so what follows it is still in the table.
        $i = count($this->open) - 1;
        while ($i >= 0 && $this->open[$i][0] === 'form') {
            $i--;
        }

        return $i >= 0 && isset(HtmlTagSets::TABLE_CONTEXT[$this->open[$i][0]]);
    }

    private function hasOpen(string $tag): bool
    {
        return ($this->openCounts[$tag] ?? 0) > 0;
    }

    private function isHtmlTextContext(): bool
    {
        return $this->foreignCount === 0 || $this->foreignNamespace() === null;
    }

    private function isIntegrationPoint(?string $tag, int $id): bool
    {
        if ($tag === 'annotation-xml') {
            return ($this->active[$id][3] ?? null) === 'math' && $this->active[$id][2];
        }

        $namespace = $this->active[$id][3] ?? null;

        return ($namespace === 'svg' && in_array($tag, ['foreignobject', 'desc', 'title'], true))
            || ($namespace === 'math' && in_array($tag, ['mi', 'mo', 'mn', 'ms', 'mtext'], true));
    }

    private function foreignNamespace(): ?string
    {
        if ($this->foreignCount === 0 || $this->open === []) {
            return null;
        }
        $id = $this->open[array_key_last($this->open)][1];
        $tag = $this->active[$id][0] ?? null;
        if ($tag === 'svg' || $tag === 'math') {
            return $tag;
        }
        if ($this->isIntegrationPoint($tag, $id)) {
            return null;
        }

        return $this->active[$id][3] ?? null;
    }

    private function annotationUsesHtml(string $source): bool
    {
        preg_match_all(
            '/\s+([^\s=\/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/',
            $source,
            $attributes,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );
        foreach ($attributes as $attribute) {
            if (strtolower($attribute[1]) !== 'encoding') {
                continue;
            }
            $value = $attribute[2] ?? $attribute[3] ?? $attribute[4] ?? '';
            if (str_contains($value, '&')) {
                $value = HtmlParser::parse($value)->plain();
            }

            return in_array(strtolower($value), ['text/html', 'application/xhtml+xml'], true);
        }

        return false;
    }

    private function closeForeign(string $tag, string $source, int $offset): void
    {
        if (
            $this->foreignCount === 0 || $this->foreignNamespace() === null
            || (!isset(HtmlTagSets::FOREIGN_BREAKOUT[$tag]) && !$this->fontBreaksForeign($tag, $source))
        ) {
            return;
        }
        $closeStart = $this->pendingForeignCloseStart ?? $offset;
        for ($i = count($this->open) - 1; $i >= 0; $i--) {
            $id = $this->open[$i][1];
            $name = $this->active[$id][0] ?? null;
            if ($this->isIntegrationPoint($name, $id)) {
                return;
            }
            if ($name !== 'svg' && $name !== 'math') {
                continue;
            }
            $count = count($this->open);
            while ($count-- > $i) {
                $id = $this->open[$count][1];
                array_pop($this->open);
                [$poppedTag, $index] = $this->active[$id];
                if ($poppedTag === 'svg' || $poppedTag === 'math') {
                    $this->foreignCount--;
                }
                if ($poppedTag === 'p') {
                    $this->paragraphCount--;
                }
                $this->openCounts[$poppedTag]--;
                $this->tokens[$poppedTag][4 * $index + 2] = $offset;
                $this->tokens[$poppedTag][4 * $index + 3] = $closeStart;
                unset($this->active[$id]);
            }
        }
        $this->pendingForeignCloseStart = null;
    }

    private function fontBreaksForeign(string $tag, string $source): bool
    {
        if ($tag !== 'font') {
            return false;
        }
        $withoutValues = preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $source);

        return $withoutValues !== null && preg_match('/\s(?:color|face|size)(?=[\s=\/>])/i', $withoutValues) === 1;
    }

    /**
     * A template is a boundary: its table content has a stack of its own.
     *
     * @param array<string, true> $parents
     * @param int $offset
     */
    private function clearToTable(array $parents, int $offset): void
    {
        $keep = count($this->open) - 1;
        while ($keep >= 0 && !isset($parents[$this->open[$keep][0]])) {
            if ($this->open[$keep][0] === 'template') {
                return;
            }
            $keep--;
        }
        if ($keep >= 0) {
            $this->popFrom($keep + 1, $offset);
        }
    }

    /**
     * A table start tag outside a cell or caption ends the open table first.
     */
    private function closeNeighborTable(int $offset): void
    {
        for ($i = $this->hasOpen('table') ? count($this->open) - 1 : -1; $i >= 0; $i--) {
            $tag = $this->open[$i][0];
            if (in_array($tag, ['td', 'th', 'caption', 'template'], true)) {
                return;
            }
            if ($tag === 'table') {
                $this->popFrom($i, $offset);

                return;
            }
        }
    }

    private function popFrom(int $at, int $offset): void
    {
        if (!isset($this->open[$at])) {
            return;
        }
        // `popToClose` keeps an anchor open for its clones; the clones a table tag causes take their start from SourceMarks.
        foreach (array_slice($this->open, $at) as [$tag, $id]) {
            $index = $this->active[$id][1];
            $this->tokens[$tag][4 * $index + 2] = $offset;
            $this->tokens[$tag][4 * $index + 3] = $offset;
        }
        $this->popToClose($this->open[$at][1], $offset);
    }

    private function closeParagraph(int $offset, ?int $explicitEnd = null): void
    {
        for ($i = count($this->open) - 1; $i >= 0; $i--) {
            [, $id] = $this->open[$i];
            $tag = $this->active[$id][0] ?? null;
            if (isset(HtmlTagSets::PARAGRAPH_SCOPE[$tag ?? ''])) {
                return;
            }
            if ($tag !== 'p') {
                continue;
            }
            $anchors = [];
            $openCount = count($this->open);
            while ($openCount > $i) {
                $openCount--;
                $popped = $this->open[$openCount][1];
                array_pop($this->open);
                [$poppedTag, $index] = $this->active[$popped];
                if ($poppedTag === 'a') {
                    $anchors[] = ['a', $popped];

                    continue;
                }
                $this->tokens[$poppedTag][4 * $index + 2] = $poppedTag === 'p' ? ($explicitEnd ?? $offset) : $offset;
                $this->tokens[$poppedTag][4 * $index + 3] = $offset;
                if ($poppedTag === 'p') {
                    $this->paragraphCount--;
                }
                $this->openCounts[$poppedTag]--;
                unset($this->active[$popped]);
            }
            array_push($this->open, ...array_reverse($anchors));

            return;
        }
    }

    private function closeEndTag(string $tag, int $start, int $end): void
    {
        if ($tag === 'head' && ($this->open === [] || $this->open[array_key_last($this->open)][0] !== 'head')) {
            return;
        }
        if ($tag === 'p') {
            $this->closeParagraph($start, $end);

            return;
        }
        if ($tag === 'body' || $tag === 'html') {
            $this->closeDocumentTag($tag, $start, $end);

            return;
        }
        $this->close($tag, $start, $end);
    }

    private function closeDocumentTag(string $tag, int $start, int $end): void
    {
        if ($tag === 'body') {
            if (!$this->terminalDocumentTail($end)) {
                return;
            }
            $this->endDocumentOwner('body', $start, $end);
            $this->bodyTerminalClosed = true;

            return;
        }
        if (!$this->bodyTerminalClosed) {
            $this->endDocumentOwner('body', $start, $start);
        }
        $this->endDocumentOwner('html', $start, $end);
    }

    private function endDocumentOwner(string $tag, int $start, int $end): void
    {
        foreach (array_reverse($this->byTag[$tag] ?? []) as [$id, $index]) {
            if (isset($this->active[$id])) {
                $this->tokens[$tag][4 * $index + 2] = $end;
                $this->tokens[$tag][4 * $index + 3] = $start;

                return;
            }
        }
    }

    private function terminalDocumentTail(int $end): bool
    {
        if ($this->terminalTailStart !== null && $end >= $this->terminalTailStart) {
            return true;
        }
        if ($this->nonTerminalThrough !== null && $end <= $this->nonTerminalThrough) {
            return false;
        }
        if (preg_match('~\A(?:' . self::TERMINAL_TOKEN . ')*\z~is', substr($this->html, $end)) === 1) {
            $this->terminalTailStart = $end;

            return true;
        }
        $cursor = $end;
        while (preg_match('~\G(?:' . self::TERMINAL_TOKEN . ')~is', $this->html, $token, 0, $cursor) === 1) {
            $cursor += strlen($token[0]);
        }
        if ($cursor === strlen($this->html)) {
            $this->terminalTailStart = $end;

            return true;
        }
        $this->nonTerminalThrough = $cursor;

        return false;
    }

    private function close(string $tag, int $start, int $end): void
    {
        if ($this->open !== []) {
            [$topTag, $topId] = $this->open[array_key_last($this->open)];
            if ($topTag === $tag) {
                $index = $this->active[$topId][1];
                $latest = $this->byTag[$tag][array_key_last($this->byTag[$tag])][0] ?? null;
                if ($latest === $topId) {
                    array_pop($this->byTag[$tag]);
                }
                array_pop($this->open);
                $this->openCounts[$tag]--;
                $this->tokens[$tag][4 * $index + 2] = $end;
                $this->tokens[$tag][4 * $index + 3] = $start;
                if ($tag === 'svg' || $tag === 'math') {
                    $this->foreignCount--;
                }
                unset($this->active[$topId]);

                return;
            }
        }
        while (($this->byTag[$tag] ?? []) !== []) {
            [$id, $index] = $this->byTag[$tag][array_key_last($this->byTag[$tag])];
            if (!isset($this->active[$id])) {
                array_pop($this->byTag[$tag]);

                continue;
            }
            $i = $this->positionInScope($tag, $id);
            if ($i === null) {
                return;
            }
            if (isset(HtmlTagSets::FORMATTING[$tag]) && $this->adoptionBlockAbove($i)) {
                $this->tokens[$tag][4 * $index + 2] = $end;
                $this->tokens[$tag][4 * $index + 3] = $start;
                array_splice($this->open, $i, 1);
                $this->openCounts[$tag]--;
                unset($this->active[$id]);

                return;
            }
            array_pop($this->byTag[$tag]);
            $this->tokens[$tag][4 * $index + 2] = $end;
            $this->tokens[$tag][4 * $index + 3] = $start;
            $this->popToClose($id, $start);

            return;
        }
    }

    /**
     * Where the element is in the open stack, or null when an element between hides it: the tree builder ignores that end
     * tag.
     */
    private function positionInScope(string $tag, int $id): ?int
    {
        $tableTag = $tag === 'table' || isset(HtmlTagSets::TABLE_CHILD[$tag]);
        $generic = !isset(HtmlTagSets::SPECIAL[$tag]) && !isset(HtmlTagSets::FORMATTING[$tag]);
        for ($i = count($this->open) - 1; $i >= 0; $i--) {
            [$name, $open] = $this->open[$i];
            if ($open === $id) {
                return $i;
            }
            $hides = match (true) {
                $tag === 'template' => false,
                $tableTag => $name === 'table' || $name === 'template',
                $generic => isset(HtmlTagSets::SPECIAL[$name]),
                default => $name !== 'button' && isset(HtmlTagSets::PARAGRAPH_SCOPE[$name]),
            };
            if ($this->active[$open][3] === null ? $hides : $this->hidesOuter($i, $tableTag || $tag === 'template')) {
                return null;
            }
        }

        return null;
    }

    /**
     * Whether the foreign element at the position has HTML content, which ordinary end tags cannot leave.
     */
    private function hidesOuter(int $position, bool $crosses): bool
    {
        [$name, $id] = $this->open[$position];
        $inner = $this->open[$position + 1][1] ?? null;

        return !$crosses && $inner !== null && $this->active[$inner][3] === null && $this->isIntegrationPoint($name, $id);
    }

    private function popToClose(int $id, int $start): void
    {
        while ($this->open !== []) {
            [, $popped] = array_pop($this->open);
            $poppedTag = $this->active[$popped][0] ?? null;
            if ($poppedTag !== null) {
                $this->openCounts[$poppedTag]--;
            }
            if ($popped !== $id && $poppedTag !== 'a' && isset($this->active[$popped])) {
                [$poppedTag, $poppedIndex] = $this->active[$popped];
                $this->tokens[$poppedTag][4 * $poppedIndex + 2] = $start;
                $this->tokens[$poppedTag][4 * $poppedIndex + 3] = $start;
            }
            if (in_array($poppedTag, ['svg', 'math'], true)) {
                $this->foreignCount--;
            }
            if ($poppedTag === 'p') {
                $this->paragraphCount--;
            }
            unset($this->active[$popped]);
            if ($popped === $id) {
                return;
            }
        }
    }

    private function adoptionBlockAbove(int $index): bool
    {
        for ($i = $index + 1, $count = count($this->open); $i < $count; $i++) {
            $tag = $this->active[$this->open[$i][1]][0] ?? null;
            if ($tag === 'button' || isset(HtmlTagSets::PARAGRAPH_BREAKOUT[$tag ?? ''])) {
                return true;
            }
        }

        return false;
    }
}
