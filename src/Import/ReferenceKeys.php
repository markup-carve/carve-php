<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Inline\Chars;

/**
 * C2-H-185: whether a Carve label can hold a reference key. A backslash before a character stays in the key (C2-I-079).
 *
 * @internal
 */
final class ReferenceKeys
{
    /**
     * @var string
     */
    public const UNSPELLABLE = 'no label spells the key';

    /**
     * C2-I-077: `%%` after a space starts a comment, also in a label.
     */
    public static function holdsComment(string $key): bool
    {
        return str_contains($key, '%%') && preg_match('/[ \x{A0}]%%/u', $key) === 1;
    }

    /**
     * C2-I-076: an unescaped `]` ends the label of a full reference.
     */
    public static function unspellable(string $key): bool
    {
        return self::holdsBracket($key, ']') || self::holdsComment($key);
    }

    /**
     * C2-B-083: no definition label holds an unescaped bracket.
     */
    public static function undefinable(string $key): bool
    {
        return self::holdsBracket($key, '[]');
    }

    /**
     * Whether no label spells `key` where `node` stands.
     */
    public static function unspelled(HtmlNode $node, string $key, bool $djotNestedLabel = false): bool
    {
        return (self::unspellable($key) && !self::spelledByText($node, $key, $djotNestedLabel)) || self::splitsCell($node, $key);
    }

    private static function holdsBracket(string $key, string $brackets): bool
    {
        return strpbrk($key, $brackets) !== false
            && strpbrk(preg_replace('/\\\\./su', '', $key) ?? $key, $brackets) !== false;
    }

    /**
     * C2-I-072: the text of a collapsed reference spells its key, with the brackets in it; a heading may resolve it (C2-H-198).
     * C2-I-074: alt text is not parsed, so no comment starts in it.
     */
    private static function spelledByText(HtmlNode $node, string $key, bool $djotNestedLabel): bool
    {
        $collapsed = $node->has('data-carve-ref-collapsed');
        $shortcut = $node->has('data-carve-ref-shortcut');
        if ($node->name === 'img' && !self::holdsBracket($key, ']')) {
            return $collapsed !== $shortcut && Chars::fold($node->attr('alt') ?? '') === $key;
        }

        $hasLabel = trim($node->plain(), " \t\n\r\f") !== '';
        if ($djotNestedLabel && !$hasLabel) {
            $pending = $node->children;
            while ($pending !== []) {
                $child = array_pop($pending);
                if ($child->isElement('img') || $child->isElement('a')) {
                    $hasLabel = true;

                    break;
                }
                foreach ($child->children as $nested) {
                    $pending[] = $nested;
                }
            }
        }

        return $collapsed && !$shortcut && $hasLabel && !self::holdsComment($key);
    }

    /**
     * C2-B-169: in a table cell a backslash before `|` escapes the pipe, so none can stay in the key there.
     */
    private static function splitsCell(HtmlNode $node, string $key): bool
    {
        if (!str_contains($key, '\\|') || preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\\|/', $key) !== 1) {
            return false;
        }
        $parent = $node->parent;
        while ($parent !== null && $parent->name !== 'td' && $parent->name !== 'th') {
            $parent = $parent->parent;
        }

        return $parent !== null;
    }
}
