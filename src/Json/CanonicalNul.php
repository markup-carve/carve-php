<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * Canonical JSON with each NUL in its string values as U+FFFD, as the engine reader read opaque values. Member names,
 * which a colon follows, keep theirs.
 *
 * @internal
 */
final class CanonicalNul
{
    /**
     * @var string
     */
    public const ESCAPE = '\u0000';

    /**
     * @var string
     */
    private const MEMBER_COLON = ':';

    public function replaced(string $canonical): string
    {
        return (string)preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*+"(:?)/s', $this->inString(...), $canonical);
    }

    /**
     * @param array<string> $string A JSON string and the colon behind it, if any.
     */
    private function inString(array $string): string
    {
        if ($string[1] === self::MEMBER_COLON) {
            return $string[0];
        }

        return (string)preg_replace_callback('/\\\\(?:u0000|.)/s', $this->inEscape(...), $string[0]);
    }

    /**
     * @param array<string> $escape
     */
    private function inEscape(array $escape): string
    {
        return $escape[0] === self::ESCAPE ? "\u{FFFD}" : $escape[0];
    }
}
