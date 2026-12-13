<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Djot's block scanner consumes some line breaks beside interrupting rows inside an inline code span.
 *
 * @internal
 */
final class DjotCodeBoundaryLines
{
    public static function join(string $content): string
    {
        if (!str_contains($content, "\n")) {
            return $content;
        }
        $lines = explode("\n", $content);
        $joins = [];
        $consumed = [];
        for ($at = count($lines) - 2; $at >= 0; $at--) {
            $kind = self::marker($lines[$at]);
            if ($kind === null || isset($consumed[$at])) {
                continue;
            }
            if ($at > 0 && $lines[$at - 1] !== '') {
                $joins[$at - 1] = true;
                $previous = self::marker($lines[$at - 1]);
                if ($previous !== null && ($kind !== 'table' || $previous !== 'table')) {
                    $consumed[$at - 1] = true;
                }
            } elseif ($at > 0 && $lines[$at + 1] !== '') {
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

    private static function marker(string $line): ?string
    {
        if (preg_match('/\A\*{3,}\r?\z/u', $line) === 1) {
            return 'star';
        }

        if (preg_match('/\A\|[^\r\n]*\|\r?\z/u', $line) !== 1) {
            return null;
        }
        $pipe = strrpos($line, '|');
        $slashes = 0;
        for ($at = $pipe - 1; $at >= 0 && $line[$at] === '\\'; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 0 ? 'table' : null;
    }
}
