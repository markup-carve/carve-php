<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * In GFM a definition line is paragraph text, so the line below it continues that paragraph unless it starts a block
 * that can interrupt one. The block reader starts a definition as its own block; rewrite the next line so it still
 * reads as paragraph text, and leave a definition underlined as a setext heading to GFM.
 *
 * @internal
 */
final class GfmAbbreviationFollowers
{
    public static function protect(string $input): string
    {
        if (!str_contains($input, '*[')) {
            return $input;
        }
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $input) ?: [];
        $fence = '';
        foreach ($lines as $i => $line) {
            $body = rtrim($line, "\r\n");
            if (!isset($lines[$i + 1]) || GfmAbbreviationCodeFold::inFence($body, $fence)) {
                continue;
            }
            $definition = GfmDefinitionLine::read($body);
            if ($definition === null) {
                continue;
            }
            $prefix = $definition->next();
            $next = rtrim($lines[$i + 1], "\r\n");
            if (!str_starts_with($next, $prefix)) {
                continue;
            }
            $ending = substr($lines[$i + 1], strlen($next));
            $content = substr($next, strlen($prefix));
            if (preg_match('/\A {0,3}(?:=+|-+)[ \t]*\z/', $content) === 1) {
                self::underlined($lines, $i);

                continue;
            }
            $follower = self::follower($content);
            if ($follower !== null) {
                $lines[$i + 1] = $prefix . $follower . $ending;
            }
        }

        return implode('', $lines);
    }

    /**
     * Escape the definition lines a setext underline turns into heading text, from the underline up.
     *
     * @param array<string> $lines
     * @param int $at
     */
    private static function underlined(array &$lines, int $at): void
    {
        for ($i = $at; $i >= 0; $i--) {
            $definition = GfmDefinitionLine::read(rtrim($lines[$i], "\r\n"));
            if ($definition === null) {
                break;
            }
            $lines[$i] = substr_replace($lines[$i], '\\', strlen($definition->prefix), 0);
            if ($definition->opensItem) {
                break;
            }
        }
    }

    /**
     * The paragraph-continuation spelling of a line that would otherwise start a block, or null when it needs none.
     */
    private static function follower(string $content): ?string
    {
        $text = ltrim($content, " \t");
        if ($text === '' || str_starts_with($text, '*[')) {
            return null;
        }
        if (preg_match('/\A([0-9]{1,9})([.)])(?=[ \t]|\z)/', $text, $marker) === 1) {
            $empty = trim(substr($text, strlen($marker[0]))) === '';

            return $marker[1] !== '1' || $empty ? $marker[1] . '\\' . substr($text, strlen($marker[1])) : null;
        }
        if (preg_match('/\A[*+][ \t]*\z/', $text) === 1) {
            return '\\' . $text;
        }
        $indent = strlen($content) - strlen($text);

        return $indent >= 4 || str_contains(substr($content, 0, $indent), "\t") ? $text : null;
    }
}
