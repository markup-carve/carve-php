<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\UrlPolicy;

/**
 * Internal: the authored attributes a standard extension writes on its own element, filtered like the carve-js
 * `authorAttrs` (no event handlers, no unsafe names, URL values through the policy, no active CSS).
 *
 * @internal
 */
final class AuthorAttrs
{
    /**
     * @var array<string, true>
     */
    private const URL_NAMES = [
        'href' => true,
        'src' => true,
        'poster' => true,
        'xlink:href' => true,
    ];

    /**
     * @var array<string, string>
     */
    private const NAMED_REFS = [
        'colon' => ':',
        'semi' => ';',
        'sol' => '/',
        'tab' => "\t",
        'newline' => "\n",
        'lpar' => '(',
        'rpar' => ')',
        'amp' => '&',
        'quot' => '"',
        'apos' => "'",
        'nbsp' => "\u{a0}",
    ];

    /**
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     * @param array<string> $consumed Lowercase keys the renderer reads and does not write.
     * @param string|null $element
     *
     * @return string
     */
    public static function write(?Attributes $attrs, RenderHost $host, array $consumed = [], ?string $element = null): string
    {
        if ($attrs === null) {
            return '';
        }
        $out = '';
        if ($attrs->id !== null) {
            $out .= ' id="' . $host->attribute('id', $attrs->id) . '"';
        }
        if ($attrs->classes !== null) {
            // C2-H-012: a repeated class is written once, at its first place.
            $out .= ' class="' . RenderHost::escapeAttribute(implode(' ', array_unique($attrs->classes, SORT_STRING))) . '"';
        }
        foreach ($attrs->keyValues ?? [] as [$name, $value]) {
            $out .= self::pair($name, $value, $host, $consumed, $element);
        }

        return $out;
    }

    /**
     * @param string $name
     * @param string $value
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     * @param array<string> $consumed
     * @param string|null $element
     */
    private static function pair(string $name, string $value, RenderHost $host, array $consumed, ?string $element): string
    {
        $lower = strtolower($name);
        if (
            preg_match('/^[a-z_:][\w:.-]*$/i', $name) !== 1 || str_starts_with($lower, 'on')
            || in_array($lower, Tables::URL_DROPPED_ATTRIBUTES['name'], true)
            || in_array($lower, $consumed, true) || ($lower === 'style' && $host->stripAuthoredStyle)
        ) {
            return '';
        }
        if (
            isset(self::URL_NAMES[$lower]) && !$host->isUrlAllowed($value)
            || isset(Tables::URL_LIST_ATTRIBUTES[$lower]) && !self::urlListAllowed($value, Tables::URL_LIST_ATTRIBUTES[$lower], $host)
            || $lower === 'style' && self::styleIsDangerous($value)
        ) {
            return ' ' . $name . '=""';
        }

        return ' ' . $name . '="' . $host->attribute($name, self::authoredValue($lower, $value), $element) . '"';
    }

    /**
     * C2-H-161: every token of a URL list attribute passes the URL policy, or the whole value is written empty.
     */
    private static function urlListAllowed(string $value, bool $commas, RenderHost $host): bool
    {
        foreach (preg_split($commas ? '/[\s,]+/' : '/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (!$host->isUrlAllowed($token)) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-H-161: an authored value passes the tests of the core renderer, whatever the key: a denied scheme before the
     * first colon, of the whole value or of one entry of a URL list, and active CSS (C2-H-162).
     */
    private static function authoredValue(string $lower, string $value): string
    {
        if ($lower !== 'style' && !str_contains($value, ':')) {
            return $value;
        }
        if (UrlPolicy::authoredValueFails($value)) {
            return '';
        }
        if (isset(Tables::URL_LIST_ATTRIBUTES[$lower])) {
            $sep = Tables::URL_LIST_ATTRIBUTES[$lower] ? '/[\s,]+/' : '/\s+/';
            foreach (preg_split($sep, $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                if (UrlPolicy::authoredValueFails($token)) {
                    return '';
                }
            }
        }

        return $lower === 'style' && AttrWriter::styleFails($value) ? '' : $value;
    }

    public static function value(?Attributes $attrs, string $name): ?string
    {
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            if (strtolower($key) === $name) {
                return $value;
            }
        }

        return null;
    }

    public static function withClass(?Attributes $attrs, string $base): Attributes
    {
        return new Attributes($attrs?->id, [$base, ...$attrs->classes ?? []], $attrs?->keyValues);
    }

    /**
     * The attributes with classes written before the authored ones.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<string> $before
     * @param array<string> $after Classes written after the authored ones.
     *
     * @return \MarkupCarve\Carve\Ast\Value\Attributes|null
     */
    public static function withClasses(?Attributes $attrs, array $before, array $after = []): ?Attributes
    {
        $classes = [...$before, ...$attrs->classes ?? [], ...$after];
        if ($classes === []) {
            return $attrs;
        }

        return new Attributes($attrs?->id, array_values($classes), $attrs?->keyValues);
    }

    /**
     * The attributes with a key added unless one of that name is authored.
     */
    public static function withDefault(?Attributes $attrs, string $name, string $value): Attributes
    {
        if ($attrs !== null && self::value($attrs, $name) !== null) {
            return $attrs;
        }

        return new Attributes($attrs?->id, $attrs?->classes, [...$attrs->keyValues ?? [], [$name, $value]]);
    }

    /**
     * The attributes with their key-value pairs replaced.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<array{string, string}> $pairs
     *
     * @return \MarkupCarve\Carve\Ast\Value\Attributes|null
     */
    public static function withPairs(?Attributes $attrs, array $pairs): ?Attributes
    {
        $pairs = array_values($pairs);
        if ($attrs?->id === null && $attrs?->classes === null && $pairs === []) {
            return null;
        }

        return new Attributes($attrs?->id, $attrs?->classes, $pairs === [] ? null : $pairs);
    }

    /**
     * A style value that can fetch or execute, after entity and CSS escapes are decoded.
     */
    public static function styleIsDangerous(string $value): bool
    {
        $value = (string)preg_replace('~/\*.*?\*/~s', '', $value);
        $value = (string)preg_replace_callback('/&(#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', static function (array $m): string {
            $body = $m[1];
            if ($body[0] === '#') {
                $cp = strtolower($body[1] ?? '') === 'x' ? (int)hexdec(substr($body, 2)) : (int)substr($body, 1);

                return $cp <= 0x10FFFF ? mb_chr($cp, 'UTF-8') : $m[0];
            }

            return self::NAMED_REFS[strtolower($body)] ?? $m[0];
        }, $value);
        $value = (string)preg_replace_callback('/\\\\([0-9a-f]{1,6}\s?|.)/is', static function (array $m): string {
            if (ctype_xdigit($m[1][0])) {
                $cp = (int)hexdec(trim($m[1]));

                return $cp <= 0x10FFFF ? (string)mb_chr($cp, 'UTF-8') : '';
            }

            return $m[1];
        }, $value);
        $compact = (string)preg_replace('/\s+/u', '', strtolower($value));
        foreach (['expression(', 'url(', '@import', 'behavior:', '-moz-binding', 'javascript:'] as $needle) {
            if (str_contains($compact, $needle)) {
                return true;
            }
        }

        return false;
    }
}
