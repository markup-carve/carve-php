<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Attrs;

/**
 * The canonical source carried by an abbreviation template (C2-H-179, C2-W-047 to C2-W-055).
 *
 * @internal
 */
final class AbbreviationSource
{
    /**
     * @param array<\MarkupCarve\Carve\Node> $run
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     *
     * @return string
     */
    public static function run(array $run, RenderLog $log): string
    {
        $source = [];
        foreach ($run as $node) {
            $key = $node->f['key'] ?? '';
            $expansion = $node->f['expansion'] ?? '';
            $lang = $node->f['lang'] ?? null;
            $source[] = self::definition(
                is_string($key) ? $key : '',
                is_string($expansion) ? $expansion : '',
                $node->attrs(),
                is_string($lang) ? $lang : null,
                $log,
            );
        }

        return implode("\n\n", $source);
    }

    /**
     * The canonical source of one definition, its attribute block on the line before; what has no exact spelling is
     * reported.
     *
     * @param string $key
     * @param string $expansion
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     *
     * @return string
     */
    public static function definition(string $key, string $expansion, ?Attrs $attrs, ?string $lang, RenderLog $log): string
    {
        if (
            preg_match('/^[A-Za-z0-9]+$/D', $key) !== 1 || $expansion === ''
            || strpbrk($expansion, "\r\n") !== false || str_ends_with($expansion, ' ') || str_ends_with($expansion, "\t")
        ) {
            $log->loss('field-unspellable', 'warning', ['what' => 'this abbreviation definition exactly']);
        }
        // C2-W-055: each line break becomes one space in the nearest spelling.
        $expansion = rtrim((string)preg_replace('/\r\n|\r|\n/', ' ', $expansion), " \t");
        $line = self::attributes($attrs, $lang, $log);

        return ($line === '' ? '' : $line . "\n") . '*[' . $key . ']: ' . $expansion;
    }

    /**
     * C2-W-048 to C2-W-050: one canonical attribute block for a node.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     *
     * @return string
     */
    public static function attributes(?Attrs $attrs, ?string $lang, RenderLog $log): string
    {
        $parts = [];
        if ($attrs !== null) {
            if ($attrs->id !== null && strpbrk($attrs->id, "\r\n") === false) {
                $parts[] = self::name($attrs->id) ? '#' . $attrs->id : 'id=' . self::quoted($attrs->id);
            } elseif ($attrs->id !== null) {
                self::lostAttribute($log);
            }
            foreach ($attrs->classes as $class) {
                $part = self::classPart($class, $log);
                if ($part !== null) {
                    $parts[] = $part;
                }
            }
        }
        if ($lang !== null && preg_match('/^(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?$/D', $lang) === 1) {
            $parts[] = ':' . $lang;
        } elseif ($lang !== null) {
            self::lostAttribute($log);
        }
        if ($attrs !== null) {
            foreach ($attrs->pairs as [$key, $value]) {
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/D', $key) !== 1 || strpbrk($value, "\r\n") !== false) {
                    self::lostAttribute($log);

                    continue;
                }
                $parts[] = self::keyPart($key, $value);
            }
        }

        return $parts === [] ? '' : '{' . implode(' ', $parts) . '}';
    }

    /**
     * @param string $class
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     *
     * @return string|null
     */
    private static function classPart(string $class, RenderLog $log): ?string
    {
        if ($class === '' || strpbrk($class, " \t\r\n") !== false) {
            self::lostAttribute($log);
        }
        if (strpbrk($class, "\r\n") !== false) {
            return null;
        }

        return self::name($class) ? '.' . $class : 'class=' . self::quoted($class);
    }

    /**
     * C2-W-117: a supplied field with no exact source spelling reports a loss.
     *
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     *
     * @return void
     */
    private static function lostAttribute(RenderLog $log): void
    {
        $log->loss('field-unspellable', 'warning', ['what' => 'this abbreviation attribute exactly']);
    }

    /**
     * @param string $key
     * @param string $value
     *
     * @return string
     */
    private static function keyPart(string $key, string $value): string
    {
        if ($value === '') {
            return str_starts_with($key, '_') ? $key . '=""' : $key;
        }

        return $key . '=' . (strcspn($value, " \t\"'\\|}") === strlen($value) ? $value : self::quoted($value));
    }

    /**
     * @param string $value
     *
     * @return bool
     */
    private static function name(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/D', $value) === 1;
    }

    /**
     * @param string $value
     *
     * @return string
     */
    private static function quoted(string $value): string
    {
        $out = '"';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            $next = $value[$i + 1] ?? '"';
            if ($char === '"' || ($char === '\\' && ctype_punct($next))) {
                $out .= '\\';
            }
            $out .= $char;
        }

        return $out . '"';
    }
}
