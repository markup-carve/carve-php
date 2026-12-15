<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Helpers moved from the owning parser or writer to keep that class focused.
 *
 * @internal
 */
trait DjotInlineScan
{
    /**
     * @param string $text
     * @param int|null $own The `[` the scan starts at, or null to scan the whole text.
     *
     * @return int|null The `]` that closes `$own`.
     */
    private function scanBrackets(string $text, ?int $own): ?int
    {
        /** @var array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers kind, start, end and label `]` of each open opener */
        $openers = [];
        /** @var array<string, array<int, int>> $byKind the index in `$openers` of each open opener, by kind */
        $byKind = ['[' => []];
        if ($own !== null) {
            self::pushOpener($openers, $byKind, '[', $own, $own);
        }
        $length = strlen($text);
        $at = $own === null ? 0 : $own + 1;
        while ($at < $length) {
            $at += strcspn($text, self::BRACKET_SCAN_STOPS, $at);
            if ($at >= $length) {
                break;
            }
            $skipped = $this->skippedEnd($text, $at);
            if ($skipped !== null) {
                $at = $skipped;

                continue;
            }
            $char = $text[$at];
            if ($char === '[') {
                self::pushOpener($openers, $byKind, '[', $at, $at);
                $at++;

                continue;
            }
            if ($char === ']') {
                $resume = $this->closeBracket($text, $at, $openers, $byKind, $own);
                if ($resume === null) {
                    return $this->bracketScanEnds[(int)$own];
                }
                $at = $resume;

                continue;
            }
            $at = $this->matchDelimiter($text, $at, $openers, $byKind, $own === null);
        }
        $this->dropOpeners($openers, $byKind, 0);

        return null;
    }

    /**
     * Where an escape, a verbatim span, an autolink or a footnote reference at `$at` ends; null when none starts there.
     */
    private function skippedEnd(string $text, int $at): ?int
    {
        $next = $text[$at + 1] ?? '';

        return match ($text[$at]) {
            '\\' => $next === '' ? null : $at + 2,
            '`' => $this->findVerbatimEnd($text, $at),
            '<' => $this->findAutolinkEnd($text, $at),
            '{' => $this->skipQuotedAttributes($text, $at, $next),
            '[' => $next === '^' ? self::noteRefEnd($text, $at) : null,
            default => null,
        };
    }

    private function skipQuotedAttributes(string $text, int $at, string $next): ?int
    {
        if ($this->textOrigin + $at < $this->attributeFreeEnd || str_contains(self::DELIMITERS, $next)) {
            return null;
        }

        return (new DjotAttributeOpener())->afterQuotedRun($text, $at);
    }

    /**
     * @param string $text
     * @param int $at
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param int|null $own
     *
     * @return int|null Where the scan goes on, or null once the scan's own `[` has closed.
     */
    private function closeBracket(string $text, int $at, array &$openers, array &$byKind, ?int $own): ?int
    {
        if ($byKind['['] === []) {
            return $at + 1;
        }
        $index = (int)end($byKind['[']);
        $start = $openers[$index][1];
        if (isset($openers[$index][3])) {
            $this->bracketScanEnds[$start] = $openers[$index][3];
            $this->bracketScanLabelEnds[$start] = $at;
            if ($start === $own) {
                return null;
            }
            $this->dropOpeners($openers, $byKind, $index);

            return $at + 1;
        }
        $next = $text[$at + 1] ?? '';
        if ($next === '[') {
            $this->dropOpeners($openers, $byKind, $index + 1);
            $opener = $openers[$index];
            $opener[3] = $at;
            $openers[$index] = $opener;
            $this->bracketScanEnds[$at + 1] ??= null;

            return $at + 2;
        }
        if ($next !== '(' && $next !== '{') {
            return $at + 1;
        }
        $this->bracketScanEnds[$start] = $at;
        if ($start === $own) {
            return null;
        }
        $this->dropOpeners($openers, $byKind, $index);
        if ($next === '(') {
            return $this->findLinkDestinationEnd($text, $at + 1) ?? $at + 1;
        }
        $attributeEnd = $this->findAttributeEnd($text, $at + 1);
        if ($attributeEnd !== null && $this->isValidAttrPayload(substr($text, $at + 2, $attributeEnd - $at - 2))) {
            return $attributeEnd + 1;
        }

        return $at + 1;
    }

    /**
     * djot.js `betweenMatched`: a closer matches the last opener of its kind and drops every opener after it.
     *
     * @param string $text
     * @param int $at
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param bool $whole Whether the scan reads the whole text, so its closers are the ones djot.js matches.
     */
    private function matchDelimiter(string $text, int $at, array &$openers, array &$byKind, bool $whole): int
    {
        $char = $text[$at];
        $next = $text[$at + 1] ?? '';
        if ($char === '{') {
            if ($next !== '' && str_contains(self::DELIMITERS, $next)) {
                self::pushOpener($openers, $byKind, '{' . $next, $at, $at + 1);

                return $at + 2;
            }

            return $at + 1;
        }
        $braced = $next === '}';
        $before = $at > 0 ? $text[$at - 1] : ' ';
        if ($braced || !ctype_space($before)) {
            $kind = $braced ? '{' . $char : $char;
            $index = ($byKind[$kind] ?? []) === [] ? null : end($byKind[$kind]);
            if ($index !== null && $openers[$index][2] !== $at - 1) {
                if ($whole) {
                    $this->delimiterScanEnds[$openers[$index][1]] = $at;
                    $this->recordPair($openers[$index][2], $at);
                }
                $this->dropOpeners($openers, $byKind, $index);

                return $at + ($braced ? 2 : 1);
            }
        }
        if ($braced || $next === '' || ctype_space($next) || str_contains('+=-', $char)) {
            return $at + ($braced ? 2 : 1);
        }
        if ($char === "'" && $at > 0 && !str_contains(" \t\r\n\"'-([", $before)) {
            return $at + 1;
        }
        self::pushOpener($openers, $byKind, $char, $at, $at);

        return $at + 1;
    }

    /**
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param int $end
     * @param int $start
     * @param string $kind
     */
    private static function pushOpener(array &$openers, array &$byKind, string $kind, int $start, int $end): void
    {
        $byKind[$kind][] = count($openers);
        $openers[] = [$kind, $start, $end];
    }

    /**
     * Drops the opener at `$index` and every opener after it, as djot.js `clearOpeners` does; a dropped `[` closes
     * nowhere.
     *
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param int $index
     */
    private function dropOpeners(array &$openers, array &$byKind, int $index): void
    {
        for ($last = count($openers) - 1; $last >= $index; $last--) {
            [$kind, $start] = $openers[$last];
            if ($kind === '[' && !array_key_exists($start, $this->bracketScanEnds)) {
                $this->bracketScanEnds[$start] = null;
            }
            array_pop($byKind[$kind]);
            array_pop($openers);
        }
    }

    /**
     * Djot's block scanner consumes selected breaks beside interrupting rows inside an inline code span.
     */
    private function joinCodeBoundaryLines(string $content): string
    {
        if (!str_contains($content, "\n")) {
            return $content;
        }
        $lines = explode("\n", $content);
        $joins = [];
        $consumed = [];
        $tableAnchor = false;
        for ($at = count($lines) - 2; $at >= 0; $at--) {
            $markerForm = $this->codeBoundaryMarker($lines[$at]);
            if ($markerForm === null) {
                $tableAnchor = false;

                continue;
            }
            if (isset($consumed[$at])) {
                continue;
            }
            if ($markerForm === 'star-spaced' || $markerForm === 'table-spaced') {
                if ($markerForm === 'table-spaced' && $tableAnchor && $at > 0) {
                    $joins[$at - 1] = true;
                    $previous = $this->codeBoundaryMarker($lines[$at - 1]);
                    if ($previous !== null && !str_starts_with($previous, 'table')) {
                        $consumed[$at - 1] = true;
                    }
                }
                $joins[$at] = true;
                if ($markerForm === 'star-spaced') {
                    $tableAnchor = false;
                }

                continue;
            }
            $tableAnchor = $markerForm === 'table';
            if ($at > 0 && $lines[$at - 1] !== '') {
                $joins[$at - 1] = true;
                $previous = $this->codeBoundaryMarker($lines[$at - 1]);
                if ($previous !== null && ($markerForm !== 'table' || !str_starts_with($previous, 'table'))) {
                    $consumed[$at - 1] = true;
                }
            } elseif ($at > 0) {
                $joins[$at] = true;
            }
        }
        if ($joins === []) {
            return $content;
        }
        $result = $lines[0];
        for ($at = 1, $count = count($lines); $at < $count; $at++) {
            $result .= (isset($joins[$at - 1]) ? ' ' : "\n") . $lines[$at];
        }

        return $result;
    }

    private function codeBoundaryMarker(string $line): ?string
    {
        if (preg_match('/\A\*{3,}[ \t]+\r?\z/u', $line) === 1) {
            return 'star-spaced';
        }
        if (preg_match('/\A\*{3,}\r?\z/u', $line) === 1) {
            return 'star';
        }
        $spaced = preg_match('/\A\|[^\r\n]*\|[ \t]+\r?\z/u', $line) === 1;
        if (!$spaced && preg_match('/\A\|[^\r\n]*\|\r?\z/u', $line) !== 1) {
            return null;
        }
        if ($spaced) {
            return 'table-spaced';
        }
        $pipe = strrpos($line, '|');
        $slashes = 0;
        for ($at = $pipe - 1; $at >= 0 && $line[$at] === '\\'; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 0 ? 'table' : null;
    }
}
