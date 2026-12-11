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
     * @var string
     */
    private const TERMINAL_TOKEN = '\s+|<!--.*?-->|<!--(?:(?!-->).)*\z|<![^>]*>|<\?[^>]*>|<\/\s*>'
        . '|<\/(?!body(?=[\s>]))[A-Za-z][A-Za-z0-9:-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>';

    /**
     * HTML start tags that close an open paragraph in the tree builder.
     *
     * @var array<string, true>
     */
    private const PARAGRAPH_BREAKOUT = [
        'address' => true,
        'article' => true,
        'aside' => true,
        'blockquote' => true,
        'center' => true,
        'dd' => true,
        'details' => true,
        'dialog' => true,
        'dir' => true,
        'div' => true,
        'dl' => true,
        'dt' => true,
        'fieldset' => true,
        'figcaption' => true,
        'figure' => true,
        'footer' => true,
        'form' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'header' => true,
        'hgroup' => true,
        'hr' => true,
        'li' => true,
        'listing' => true,
        'main' => true,
        'menu' => true,
        'nav' => true,
        'ol' => true,
        'p' => true,
        'plaintext' => true,
        'pre' => true,
        'search' => true,
        'section' => true,
        'summary' => true,
        'table' => true,
        'ul' => true,
        'xmp' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const FORMATTING = [
        'a' => true,
        'b' => true,
        'big' => true,
        'code' => true,
        'em' => true,
        'font' => true,
        'i' => true,
        'nobr' => true,
        's' => true,
        'small' => true,
        'strike' => true,
        'strong' => true,
        'tt' => true,
        'u' => true,
    ];

    /**
     * Table children ignored by the HTML5 tree builder outside a table.
     *
     * @var array<string, true>
     */
    private const TABLE_CHILD = [
        'caption' => true,
        'col' => true,
        'colgroup' => true,
        'tbody' => true,
        'td' => true,
        'tfoot' => true,
        'th' => true,
        'thead' => true,
        'tr' => true,
    ];

    /**
     * HTML start tags that leave SVG or MathML foreign-content mode.
     *
     * @var array<string, true>
     */
    private const FOREIGN_BREAKOUT = [
        'b' => true,
        'big' => true,
        'blockquote' => true,
        'body' => true,
        'br' => true,
        'center' => true,
        'code' => true,
        'dd' => true,
        'div' => true,
        'dl' => true,
        'dt' => true,
        'em' => true,
        'embed' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'head' => true,
        'hr' => true,
        'i' => true,
        'img' => true,
        'li' => true,
        'listing' => true,
        'menu' => true,
        'meta' => true,
        'nobr' => true,
        'ol' => true,
        'p' => true,
        'pre' => true,
        'ruby' => true,
        's' => true,
        'small' => true,
        'span' => true,
        'strong' => true,
        'strike' => true,
        'sub' => true,
        'sup' => true,
        'table' => true,
        'tt' => true,
        'u' => true,
        'ul' => true,
        'var' => true,
    ];

    /**
     * @var array<string, array<int, int>>
     */
    private array $tokens = [];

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

    private int $foreignCount = 0;

    private int $paragraphCount = 0;

    private string $html = '';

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
            if ($tag !== null) {
                if ($tag[0] === '#') {
                    $this->pendingForeignCloseStart = null;
                }
                $this->append($tag, $source, $offset, $at, $end);
            }
        }

        return $this->tokens;
    }

    private function tag(string $source, int $offset, int $end): ?string
    {
        if (preg_match('/^<([A-Za-z][A-Za-z0-9:-]*)\b/', $source, $name) === 1) {
            $tag = strtolower($name[1]);
            if (isset(self::TABLE_CHILD[$tag]) && !$this->hasOpen('table') && $this->isHtmlTextContext()) {
                return null;
            }
            if ($tag === 'head' && $this->hasOpen('table') && !$this->hasOpen('template')) {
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
                && isset(self::PARAGRAPH_BREAKOUT[$tag]) && !$this->hasOpen('select')
            ) {
                $this->closeParagraph($offset);
            }
            if (
                in_array(
                    $tag,
                    ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext'],
                    true,
                ) && $this->isHtmlTextContext()
            ) {
                $this->raw = $tag;
            }

            return $tag;
        }
        if (stripos($source, '<!doctype') === 0) {
            return '#doctype';
        }
        if (str_starts_with($source, '<![CDATA[') && !$this->isHtmlTextContext()) {
            return null;
        }
        if (str_starts_with($source, '<!') || str_starts_with($source, '<?') || preg_match('/^<\/\s*>/', $source) === 1) {
            return '#comment';
        }
        if (preg_match('/^<\/\s*([A-Za-z][A-Za-z0-9:-]*)\b/', $source, $name) === 1) {
            $endTag = strtolower($name[1]);
            if ($this->foreignCount > 0 && !$this->isHtmlTextContext() && !$this->hasOpen($endTag)) {
                $this->pendingForeignCloseStart = $offset;

                return null;
            }
            $this->pendingForeignCloseStart = null;
            $this->closeEndTag($endTag, $offset, $end);
        }

        return null;
    }

    private function append(string $tag, string $source, int $start, int $end, int $inputEnd): void
    {
        $this->tokens[$tag] ??= [];
        $positions = &$this->tokens[$tag];
        $index = count($positions) >> 2;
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

    private function hasOpen(string $tag): bool
    {
        return ($this->openCounts[$tag] ?? 0) > 0;
    }

    private function isHtmlTextContext(): bool
    {
        return $this->foreignNamespace() === null;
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
            || (!isset(self::FOREIGN_BREAKOUT[$tag]) && !$this->fontBreaksForeign($tag, $source))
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

    private function closeParagraph(int $offset, ?int $explicitEnd = null): void
    {
        for ($i = count($this->open) - 1; $i >= 0; $i--) {
            [, $id] = $this->open[$i];
            $tag = $this->active[$id][0] ?? null;
            if ($tag === 'template' || $tag === 'button') {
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
            for ($i = count($this->open) - 1; $i >= 0; $i--) {
                if ($this->open[$i][1] === $id) {
                    break;
                }
                if (($this->active[$this->open[$i][1]][0] ?? null) === 'template') {
                    return;
                }
            }
            if (isset(self::FORMATTING[$tag]) && $this->adoptionBlockAbove($i)) {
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
            if ($tag === 'button' || isset(self::PARAGRAPH_BREAKOUT[$tag ?? ''])) {
                return true;
            }
        }

        return false;
    }
}
