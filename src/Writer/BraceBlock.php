<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * The brace block of a node (C2-W-047 to C2-W-050): the id, the classes, the language, the keys.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class BraceBlock
{
    /**
     * C2-I-030: one or more ASCII letters, digits, `_` and `-`.
     *
     * @param string $text
     *
     * @return bool
     */
    public static function isName(string $text): bool
    {
        return $text !== '' && strspn($text, Tables::ATTR_NAME_CHARS) === strlen($text);
    }

    /**
     * C2-I-030: an ASCII letter or `_`, then name characters.
     *
     * @param string $text
     *
     * @return bool
     */
    public static function isKey(string $text): bool
    {
        return self::isName($text) && str_contains(Tables::ATTR_KEY_FIRST, $text[0]);
    }

    /**
     * C2-I-032: no space, tab, quote, backslash, pipe or closing brace.
     *
     * @param string $value
     *
     * @return bool
     */
    public static function isUnquoted(string $value): bool
    {
        return $value !== '' && strpbrk($value, Tables::ATTR_UNQUOTED_VALUE_EXCLUDED . "\n\r") === false;
    }

    /**
     * C2-I-033: a double quote takes a backslash, and so does a backslash before ASCII punctuation or the closing quote.
     * C2-W-098: in a table row a pipe takes one too, and with `$ticks` a backtick (C2-B-169).
     *
     * @param string $value
     * @param bool $pipes
     * @param bool $ticks
     *
     * @return string
     */
    public static function quoted(string $value, bool $pipes = false, bool $ticks = false): string
    {
        $out = Position::OUTPUT_QUOTE;
        $n = strlen($value);
        for ($i = 0; $i < $n; $i++) {
            $c = $value[$i];
            $next = $i + 1 < $n ? $value[$i + 1] : Position::OUTPUT_QUOTE;
            if (
                $c === Position::OUTPUT_QUOTE || ($c === Atom::ESCAPE && Text::isPunct($next)) || ($pipes
                && $c === Shape::PIPE) || ($ticks && $c === Atom::TICK)
            ) {
                $out .= '\\';
            }
            $out .= $c;
        }

        return $out . Position::OUTPUT_QUOTE;
    }

    /**
     * @param string $key
     * @param string $value
     * @param bool $pipes
     *
     * @return string
     */
    public static function keyPart(string $key, string $value, bool $pipes): string
    {
        // C2-W-049, C2-I-031: a bare key does not start with `_`.
        if ($value === '') {
            return str_starts_with($key, '_') ? $key . '=""' : $key;
        }

        return $key . '=' . (self::isUnquoted($value) ? $value : self::quoted($value, $pipes));
    }

    /**
     * C2-W-048: the brace block of `$node`, or the empty string when there is nothing to write.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array{mark?: string, preKeys?: array<array{0: string, 1: string}>,
     *     keys?: array<array{0: string, 1: string}>, keysAfterAttrs?: bool, skipClasses?: array<int>,
     *     skipKeys?: array<string>, pipes?: bool} $extra
     * @param \MarkupCarve\Carve\Writer\NodeRead|null $read The write's read layer; callers not yet moved to it pass none.
     *
     * @return string
     */
    public static function of(Node $node, array $extra = [], ?NodeRead $read = null): string
    {
        // Most nodes carry nothing a block spells: `NodeRead::hasAttrs()` and `lang()`, read without a reader.
        $attrs = $node->attrs ?? null;
        $lang = $node->lang ?? null;
        $lang = is_string($lang) ? $lang : null;
        if (
            !$attrs instanceof Attributes && !$attrs instanceof SnippetDefinitionAttrs && $lang === null
            && ($extra['mark'] ?? '') === '' && !isset($extra['preKeys']) && !isset($extra['keys'])
        ) {
            return '';
        }
        $read ??= new NodeRead();
        $parts = self::parts($read, $node, $lang, $extra);
        if (($extra['mark'] ?? '') !== '') {
            array_unshift($parts, $extra['mark']);
        }

        return $parts === [] ? '' : '{' . implode(' ', $parts) . '}';
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string|null $lang
     * @param array{mark?: string, preKeys?: array<array{0: string, 1: string}>,
     *     keys?: array<array{0: string, 1: string}>, keysAfterAttrs?: bool, skipClasses?: array<int>,
     *     skipKeys?: array<string>, pipes?: bool} $extra
     *
     * @return array<string>
     */
    private static function parts(NodeRead $read, Node $node, ?string $lang, array $extra): array
    {
        $pipes = $extra['pipes'] ?? false;
        $parts = self::idPart($read->attrId($node), $pipes);
        $skip = $extra['skipClasses'] ?? [];
        foreach ($read->attrClasses($node) as $at => $class) {
            if (!in_array($at, $skip, true)) {
                // C2-W-048: a class the `.name` form cannot hold is a quoted `class` key at its place.
                $parts[] = self::isName($class) ? '.' . $class : 'class=' . self::quoted($class, $pipes);
            }
        }
        if ($lang !== null) {
            $parts[] = ':' . $lang;
        }

        return array_merge($parts, self::orderedKeys($read->attrKeyValues($node), $extra, $pipes));
    }

    /**
     * @param array<int, array{string, string}> $pairs
     * @param array{preKeys?: array<array{0: string, 1: string}>, keys?: array<array{0: string, 1: string}>,
     *     keysAfterAttrs?: bool, skipKeys?: array<string>} $extra
     * @param bool $pipes
     *
     * @return array<string>
     */
    private static function orderedKeys(array $pairs, array $extra, bool $pipes): array
    {
        $pre = [];
        foreach ($extra['preKeys'] ?? [] as [$key, $value]) {
            $pre[] = self::keyPart($key, $value, $pipes);
        }
        $made = [];
        foreach ($extra['keys'] ?? [] as [$key, $value]) {
            $made[] = self::keyPart($key, $value, $pipes);
        }
        $kept = self::keys($pairs, $extra['skipKeys'] ?? [], $pipes);

        return ($extra['keysAfterAttrs'] ?? false)
            ? array_merge($pre, $kept, $made)
            : array_merge($pre, $made, $kept);
    }

    /**
     * @param string|null $id
     * @param bool $pipes
     *
     * @return array<string>
     */
    private static function idPart(?string $id, bool $pipes): array
    {
        if ($id === null) {
            return [];
        }

        return [self::isName($id) ? '#' . $id : 'id=' . self::quoted($id, $pipes)];
    }

    /**
     * @param array<int, array{string, string}> $pairs
     * @param array<string> $skip
     * @param bool $pipes
     *
     * @return array<string>
     */
    private static function keys(array $pairs, array $skip, bool $pipes): array
    {
        $parts = [];
        foreach ($pairs as $pair) {
            if (self::isKey($pair[0]) && !in_array($pair[0], $skip, true)) {
                $parts[] = self::keyPart($pair[0], $pair[1], $pipes);
            }
        }

        return $parts;
    }
}
