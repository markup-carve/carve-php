<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * A `{...}` group read with the attribute state machine of djot.js.
 *
 * @internal
 */
final readonly class DjotAttributeGroup
{
    /**
     * @var string
     */
    private const NAME = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_:-';

    /**
     * @var string The bytes besides white space that end an id.
     */
    private const NOT_ID = '][~!@#$%^&*(){}`,.<>\\|=+/?';

    /**
     * @var string The white space of JavaScript `\s`.
     */
    private const SPACE = '/[' . DjotHtmlRenderer::JS_SPACE . ']/u';

    /**
     * @param bool $closed
     * @param int $position The offset of the closing brace, or of the first byte the group cannot hold.
     * @param array<string, string> $attributes
     */
    private function __construct(public bool $closed, public int $position, public array $attributes = [])
    {
    }

    /**
     * @param string $text
     * @param int $at The offset of the `{`.
     * @param array<string, string> $attributes What earlier groups of the same block set; a `class` key replaces their classes.
     */
    public static function read(string $text, int $at, array $attributes = []): self
    {
        $length = strlen($text);
        $at++;
        while ($at < $length) {
            $at += strspn($text, " \t\r\n", $at);
            $char = $text[$at] ?? '';
            if ($char === '') {
                break;
            }
            if ($char === '}') {
                return new self(true, $at, $attributes);
            }
            if ($char === '%') {
                $at += 1 + strcspn($text, '%}', $at + 1);
                $at += ($text[$at] ?? '') === '%' ? 1 : 0;

                continue;
            }
            $next = $char === '#' || $char === '.'
                ? self::shorthand($text, $at, $attributes)
                : self::keyValue($text, $at, $attributes);
            if ($next < 0) {
                return new self(false, -1 - $next);
            }
            $at = $next;
        }

        return new self(false, $length);
    }

    /**
     * @param string $text
     * @param int $at
     * @param array<string, string> $attributes
     *
     * @return int Where the group goes on, or `-1 - $offset` of the byte that refuses it.
     */
    private static function shorthand(string $text, int $at, array &$attributes): int
    {
        $from = $at + 1;
        $length = $text[$at] === '.' ? strspn($text, self::NAME, $from) : self::idLength($text, $from);
        $end = self::tokenEnd($text, $from + $length);
        if ($end < 0 || $length === 0) {
            return $end;
        }
        $name = substr($text, $from, $length);
        if ($text[$at] === '#') {
            $attributes['id'] = $name;
        } else {
            $classes = $attributes['class'] ?? '';
            $attributes['class'] = $classes === '' ? $name : $classes . ' ' . $name;
        }

        return $end;
    }

    private static function idLength(string $text, int $from): int
    {
        $length = strcspn($text, self::NOT_ID . " \t\r\n\f\v", $from);
        $name = substr($text, $from, $length);

        return preg_match('/[\x80-\xFF]/', $name) === 1 && preg_match(self::SPACE, $name, $space, PREG_OFFSET_CAPTURE) === 1
            ? $space[0][1] : $length;
    }

    /**
     * A name ends at the closing brace or at one white space character.
     */
    private static function tokenEnd(string $text, int $at): int
    {
        $char = $text[$at] ?? '';
        if ($char === '' || $char === '}') {
            return $at;
        }
        if (ord($char) < 128) {
            return ctype_space($char) ? $at + 1 : -1 - $at;
        }

        $width = self::spaceWidth($text, $at);

        return $width > 0 ? $at + $width : -1 - $at;
    }

    /**
     * The width of the white space character at `$at`, 0 for any other character.
     */
    public static function spaceWidth(string $text, int $at): int
    {
        $pattern = '/\A[' . DjotHtmlRenderer::JS_SPACE . ']/u';

        return preg_match($pattern, mb_strcut($text, $at, 3, 'UTF-8'), $space) === 1 ? strlen($space[0]) : 0;
    }

    /**
     * @param string $text
     * @param int $at
     * @param array<string, string> $attributes
     */
    private static function keyValue(string $text, int $at, array &$attributes): int
    {
        $end = $at + strspn($text, self::NAME, $at);
        if ($end === $at || !isset($text[$end]) || $text[$end] !== '=') {
            return isset($text[$end]) ? -1 - $end : $end;
        }
        $key = DjotInlineParser::attributeKey(substr($text, $at, $end - $at));
        $from = $end + 1;
        if (($text[$from] ?? '') === '"') {
            $close = self::quoteEnd($text, $from + 1);
            $attributes[$key] = self::value(substr($text, $from + 1, $close - $from - 1));

            return $close + 1;
        }
        $width = strspn($text, self::NAME, $from);
        if ($width === 0) {
            return isset($text[$from]) ? -1 - $from : $from;
        }
        $attributes[$key] = substr($text, $from, $width);

        return self::tokenEnd($text, $from + $width);
    }

    private static function quoteEnd(string $text, int $at): int
    {
        $length = strlen($text);
        while ($at < $length) {
            $at += strcspn($text, '"\\', $at);
            if (($text[$at] ?? '"') === '"') {
                return $at;
            }
            $at += 2;
        }

        return $length;
    }

    /**
     * djot.js reads a quoted value line by line, and joins white space within a line only.
     */
    private static function value(string $source): string
    {
        if (strpbrk($source, " \n\\") === false) {
            return $source;
        }
        $lines = array_map(
            static fn (string $line): string => preg_replace('/[ \r\n]+/', ' ', $line) ?? $line,
            preg_split('/(?<=\n)/', $source) ?: [$source],
        );

        return preg_replace('/\\\\([.,\\\\\/#!$%^&*;:{}=\-_`~+[\]()\'"?|])/', '$1', implode('', $lines)) ?? $source;
    }
}
