<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The line breaks djot.js drops inside a code span.
 *
 * @internal
 */
final class DjotCodeBoundary
{
    /**
     * Djot's block scanner consumes selected breaks beside interrupting rows inside an inline code span.
     */
    public static function join(string $content): string
    {
        if (!str_contains($content, "\n")) {
            return $content;
        }
        $lines = explode("\n", $content);
        $joins = [];
        $consumed = [];
        $tableAnchor = false;
        for ($at = count($lines) - 2; $at >= 0; $at--) {
            $markerForm = self::marker($lines[$at]);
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
                    $previous = self::marker($lines[$at - 1]);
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
                $previous = self::marker($lines[$at - 1]);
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

    private static function marker(string $line): ?string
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
