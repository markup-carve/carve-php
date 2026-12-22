<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use Normalizer;

/**
 * Helpers the rules share, over the readonly nodes of the parse.
 *
 * @internal
 */
final class Support
{
    /**
     * Whether an odd run of backslashes stands right before a byte.
     */
    public static function escaped(string $text, int $at): bool
    {
        $slashes = 0;
        while ($at > $slashes && $text[$at - 1 - $slashes] === '\\') {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    /**
     * The byte range of a node, or null when it has no position.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function bounds(Node $node): ?array
    {
        $pos = self::pos($node);

        return $pos === null ? null : [$pos->startOffset, $pos->endOffset];
    }

    public static function pos(Node $node): ?Position
    {
        $pos = $node->pos ?? null;

        return $pos instanceof Position ? $pos : null;
    }

    /**
     * @param string $id
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param array<string, string|int> $values
     * @param int $message
     *
     * @return void
     */
    public static function reportNode(string $id, Node $node, string $path, Context $c, array $values = [], int $message = 0): void
    {
        $range = self::bounds($node);
        if ($range !== null) {
            $c->report($id, $range[0], $range[1], $path, $values, $message);
        }
    }

    /**
     * The source text of a node.
     */
    public static function raw(Node $node, Context $c): string
    {
        $range = self::bounds($node);

        return $range === null ? '' : substr($c->source, $range[0], $range[1] - $range[0]);
    }

    /**
     * The child nodes of a node, an empty list for a leaf.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public static function kids(Node $node): array
    {
        // A node's constructor admits only a list of nodes as its children, so the list needs no filter.
        /** @var array<int, \MarkupCarve\Carve\Ast\Node>|null $children */
        $children = $node->children ?? null;

        return $children ?? [];
    }

    /**
     * C2-I-097: the text in NFC.
     *
     * @param string $text
     *
     * @return string
     */
    public static function nfc(string $text): string
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $text;
    }

    /**
     * A string field of a node, or null.
     */
    public static function str(Node $node, string $field): ?string
    {
        $value = $node->{$field} ?? null;
        if ($value instanceof BackedEnum) {
            return (string)$value->value;
        }

        return is_string($value) ? $value : null;
    }

    /**
     * The authored key-value pairs of a node.
     *
     * @return array<array{0: string, 1: string}>
     */
    public static function keyValues(Node $node): array
    {
        $attrs = $node->attrs ?? null;

        return $attrs instanceof Attributes ? $attrs->keyValues ?? [] : [];
    }

    /**
     * An ASCII letter or digit (the JS `isWord`).
     *
     * @param string|null $ch
     *
     * @return bool
     */
    public static function isWord(?string $ch): bool
    {
        return $ch !== null && $ch !== '' && ctype_alnum($ch[0]);
    }

    /**
     * ECMAScript WhiteSpace and LineTerminator, which `trim` removes in carve-js.
     *
     * @var string
     */
    private const JS_SPACE = '[\t\n\v\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    public static function trim(string $text): string
    {
        return self::trimEnd(self::trimStart($text));
    }

    public static function trimStart(string $text): string
    {
        return preg_replace('/^' . self::JS_SPACE . '+/u', '', $text) ?? ltrim($text, " \t\n\r\v\f");
    }

    public static function trimEnd(string $text): string
    {
        return preg_replace('/' . self::JS_SPACE . '+\z/u', '', $text) ?? rtrim($text, " \t\n\r\v\f");
    }

    /**
     * The parent path of a path that ends in `/children/N`, or null.
     *
     * @param string $path
     *
     * @return string|null
     */
    public static function parent(string $path): ?string
    {
        $split = strrpos($path, '/children/');

        return $split === false ? null : substr($path, 0, $split);
    }
}
