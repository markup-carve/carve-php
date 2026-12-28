<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Internal engine type.
 *
 * @internal
 */
final class GfmAbbreviationCodeFold
{
    /**
     * @param string $input
     * @param array<int>|null $origins Receives, per line of the result, its 1-based line in `$input`; null when no line moved.
     */
    public static function fold(string $input, ?array &$origins = null): string
    {
        $origins = null;
        if (!str_contains($input, '*[') || !str_contains($input, '`') || !str_contains($input, "\n")) {
            return $input;
        }
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $input) ?: [];
        $original = $lines;
        $fence = '';
        foreach ($lines as $i => $line) {
            if ($line === '' || !isset($lines[$i + 1])) {
                continue;
            }
            $body = rtrim($line, "\r\n");
            if (self::inFence($body, $fence)) {
                continue;
            }
            $definition = GfmDefinitionLine::read($body);
            if ($definition !== null) {
                $lines[$i] = self::foldLine($lines, $i, $definition);
            }
        }

        $kept = array_keys(array_filter($lines, static fn (string $line): bool => $line !== ''));
        if (count($kept) < count(array_filter($original, static fn (string $line): bool => $line !== ''))) {
            $origins = array_map(static fn (int $at): int => $at + 1, $kept);
        }

        return implode('', $lines);
    }

    public static function inFence(string $body, string &$fence): bool
    {
        $visible = preg_replace('/\A(?: {0,3}> ?)+/', '', $body) ?? $body;
        if ($fence !== '') {
            if (preg_match('/\A[ \t]*' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}[ \t]*\z/', $visible) === 1) {
                $fence = '';
            }

            return true;
        }
        // Leniently: a fence opened after list markers or deeper indentation also keeps its lines unfolded.
        if (preg_match('/\A[ \t]*(?:(?:[-+*]|[0-9]{1,9}[.)])[ \t]+)*(`{3,}|~{3,})/', $visible, $match) === 1) {
            $fence = $match[1];

            return true;
        }

        return false;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     * @param \MarkupCarve\Carve\Import\Hub\GfmDefinitionLine $definition
     */
    private static function foldLine(array &$lines, int $at, GfmDefinitionLine $definition): string
    {
        $content = $definition->content;
        $ending = substr($lines[$at], strlen(rtrim($lines[$at], "\r\n")));
        while (preg_match_all('/`+/', $content, $runs, PREG_OFFSET_CAPTURE) > 0) {
            $joined = false;
            foreach (self::unclosedRuns($runs[0], $content) as $fence) {
                $continuation = self::continuation($lines, $at, $definition, strlen($fence));
                if ($continuation === null) {
                    continue;
                }
                $last = $continuation;
                $ending = substr($lines[$last], strlen(rtrim($lines[$last], "\r\n")));
                for ($i = $at + 1; $i <= $last; $i++) {
                    // A paragraph strips the initial whitespace of each line (CommonMark 4.8).
                    $content .= ' ' . $definition->continued(rtrim($lines[$i], "\r\n"));
                    $lines[$i] = '';
                }
                $joined = true;

                break;
            }
            if (!$joined) {
                break;
            }
        }

        return $definition->prefix . $content . $ending;
    }

    /**
     * The backtick runs that open a code span with no closer on this line; a closed span's closer opens nothing.
     *
     * A backslash escapes the first backtick of an opener; inside a span it is literal, so closers ignore it.
     *
     * @param array<array{string, int}> $runs
     * @param string $content
     *
     * @return array<string>
     */
    private static function unclosedRuns(array $runs, string $content): array
    {
        $open = [];
        $lengths = array_map(static fn (array $run): int => strlen($run[0]), $runs);
        for ($i = 0, $count = count($runs); $i < $count; $i++) {
            $length = $lengths[$i] - self::escapedBacktick($content, $runs[$i][1]);
            if ($length === 0) {
                continue;
            }
            $closer = $i + 1;
            while ($closer < $count && $lengths[$closer] !== $length) {
                $closer++;
            }
            if ($closer < $count) {
                $i = $closer;

                continue;
            }
            $open[] = str_repeat('`', $length);
        }

        return $open;
    }

    private static function escapedBacktick(string $content, int $at): int
    {
        $backslashes = 0;
        while ($at - $backslashes > 0 && $content[$at - $backslashes - 1] === '\\') {
            $backslashes++;
        }

        return $backslashes % 2;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     * @param \MarkupCarve\Carve\Import\Hub\GfmDefinitionLine $definition
     * @param int $length
     */
    private static function continuation(array $lines, int $at, GfmDefinitionLine $definition, int $length): ?int
    {
        for ($i = $at + 1, $count = count($lines); $i < $count; $i++) {
            $content = $definition->continued(rtrim($lines[$i], "\r\n"));
            if ($content === null) {
                return null;
            }
            if (preg_match_all('/`+/', $content, $runs, PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            foreach ($runs[0] as [$fence, $position]) {
                if (strlen($fence) === $length) {
                    return $i;
                }
            }
        }

        return null;
    }
}
