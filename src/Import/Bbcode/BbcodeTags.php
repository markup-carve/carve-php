<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * The tag tables of the BBCode reader and writer (C2-T-077), and the readings of a tag's value and content.
 *
 * @internal
 */
final class BbcodeTags
{
    /**
     * @var array<string, true>
     */
    public const BLOCK = [
        'quote' => true,
        'code' => true,
        'list' => true,
        'hr' => true,
        'table' => true,
        'spoiler' => true,
        'center' => true,
        'left' => true,
        'right' => true,
    ];

    /**
     * @var array<string, string>
     */
    public const INLINE = ['b' => 'strong', 'i' => 'em', 'u' => 'u', 's' => 's', 'strike' => 'del', 'sup' => 'sup', 'sub' => 'sub'];

    /**
     * Tags whose content is literal text up to their own closer.
     *
     * @var array<string, true>
     */
    public const VERBATIM = ['code' => true, 'noparse' => true, 'c' => true, 'icode' => true];

    /**
     * Styling tags whose content is kept and whose styling is reported as dropped.
     *
     * @var array<string, true>
     */
    public const PLAIN = ['color' => true, 'size' => true, 'font' => true];

    /**
     * @var array<string, true>
     */
    public const OTHER = [
        'url' => true,
        'email' => true,
        'img' => true,
        'youtube' => true,
        'tr' => true,
        'td' => true,
        'th' => true,
        '*' => true,
    ];

    /**
     * A paragraph break in BBCode text: a blank line and the whitespace after it.
     *
     * @var string
     */
    public const PARAGRAPH_BREAK = '/\n[ \t]*\n' . JsText::SPACE . '*/u';

    public static function known(string $name): bool
    {
        return isset(self::BLOCK[$name]) || isset(self::VERBATIM[$name]) || isset(self::INLINE[$name])
            || isset(self::PLAIN[$name]) || isset(self::OTHER[$name]);
    }

    public static function isBlock(BbcodeTag|string $item): bool
    {
        return $item instanceof BbcodeTag && isset(self::BLOCK[$item->name]);
    }

    /**
     * A size parameter (`100x50`) is not an image description; the 0.1 importer wrote an empty alt for it.
     */
    public static function imageAlt(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $width = strspn($value, '0123456789');
        if ($width === 0 || ($value[$width] ?? '') !== 'x' && ($value[$width] ?? '') !== 'X') {
            return $value;
        }
        $height = strspn($value, '0123456789', $width + 1);

        return $height > 0 && $width + 1 + $height === strlen($value) ? '' : $value;
    }

    /**
     * A noparse run is literal text, including the blank lines that split paragraphs.
     */
    public static function paragraphItem(BbcodeTag $item): BbcodeTag|string
    {
        if (!$item->is('noparse')) {
            return $item;
        }
        $only = count($item->children) === 1 ? $item->children[0] : null;
        if (is_string($only) && !str_contains($only, "\n")) {
            return $item;
        }

        return $item->text();
    }

    /**
     * A list item of one paragraph is written bare, as a tight list writes it (C2-M-033).
     *
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $items
     */
    public static function itemHasBlocks(array $items): bool
    {
        foreach ($items as $item) {
            if (is_string($item) ? preg_match('/\n[ \t]*\n/', JsText::trim($item)) === 1 : self::isBlock($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A cell holding a block tag keeps its blocks (C2-A-091); the writer reports what a pipe table cannot spell.
     *
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $items
     */
    public static function cellHasBlocks(array $items): bool
    {
        foreach ($items as $item) {
            if (!is_string($item) && self::isBlock($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A leading `=` would make the fence a raw block (`[code= =html]`), so it is cut, as in 0.1.
     */
    public static function codeLanguage(BbcodeTag $tag): ?string
    {
        if ($tag->value === null) {
            return null;
        }

        return JsText::trimStart(ltrim(mb_strtolower(JsText::trim($tag->value), 'UTF-8'), '='));
    }

    public static function codeValue(BbcodeTag $tag): string
    {
        $value = $tag->text();

        return str_starts_with($value, "\n") ? substr($value, 1) : $value;
    }
}
