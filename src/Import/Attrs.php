<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Generated\ImportTables;
use MarkupCarve\Carve\Generated\Tables;

/**
 * C2-M-052 to C2-M-055: the attributes of an element as `attrs`, `lang` and `dir` of its node.
 *
 * @internal
 */
final class Attrs
{
    /**
     * Starts the whitespace report on an attribute value, which a source format authors as a title.
     *
     * @var string
     */
    public const VALUE_REPORT = 'Line break in the attribute ';

    /**
     * @var array<string, true>
     */
    private const DIRS = ['ltr' => true, 'rtl' => true, 'auto' => true];

    /**
     * @var list<string>
     */
    private const ID_ELEMENTS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'section'];

    /**
     * @var array<string, true>
     */
    private const HEADING_ID_CARRIERS = ['data-carve-explicit-id' => true, 'data-carve-generated-id' => true];

    /**
     * C2-H-186: the elements that read a carrier; any element may hold a carrier without an entry.
     *
     * @var array<string, list<string>>
     */
    private const CARRIER_ELEMENTS = [
        'data-marker' => ['ul', 'ol'],
        'data-carve-explicit-id' => self::ID_ELEMENTS,
        'data-carve-generated-id' => self::ID_ELEMENTS,
        'data-carve-ref' => ['a', 'img'],
        'data-carve-ref-collapsed' => ['a', 'img'],
        'data-carve-ref-shortcut' => ['a', 'img'],
        'data-carve-ref-attrs' => ['a', 'img'],
        'data-carve-autolink' => ['a'],
        // Only a footnote reference and a note of the footnote section read these, and their readers omit them here.
        'data-carve-footnote-label' => [],
        'data-carve-inline-footnote' => [],
        'data-carve-snippet-mark' => [],
        'data-carve-raw' => ['span'],
        'data-carve-abbreviations' => ['template'],
        'data-carve-frontmatter' => ['template'],
        'data-carve-label' => ['pre'],
        'data-carve-tight' => ['ul', 'ol'],
        'data-carve-loose' => ['ul', 'ol'],
        'data-carve-xref' => ['a'],
        'data-carve-caption-number' => ['span'],
        'data-carve-div' => ['div'],
        'data-carve-line-block' => ['div'],
        'data-carve-snippets' => ['template'],
    ];

    public static function isCarrier(string $name): bool
    {
        return isset(ImportTables::CARRIERS[$name]) || $name === 'data-carve-frontmatter';
    }

    /**
     * C2-H-186: the Read on column of the carrier table.
     */
    private static function readsCarrier(HtmlNode $node, string $name): bool
    {
        if ($name === 'data-carve-source-level' || ($node->name === 'div' && isset(self::HEADING_ID_CARRIERS[$name]))) {
            return BlockReader::headingLevel($node) !== null;
        }

        return in_array($node->name, self::CARRIER_ELEMENTS[$name] ?? [$node->name], true);
    }

    /**
     * C2-I-030: a key is an ASCII letter or `_`, then letters, digits, `_` and `-`.
     */
    public static function isKey(string $name): bool
    {
        return $name !== '' && strspn($name, Tables::ATTR_KEY_FIRST, 0, 1) === 1
            && strspn($name, Tables::ATTR_KEY_REST, 1) === strlen($name) - 1;
    }

    /**
     * C2-I-030: the values `{:tag}` spells. Any other `lang` is an ordinary key (C2-M-052).
     */
    private static function isLanguageTag(string $value): bool
    {
        return preg_match('/^(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?$/D', $value) === 1;
    }

    /**
     * Whether the fields of `of()` hold a `lang`, as the field or as a key.
     *
     * @param array<string, mixed> $mapped
     */
    public static function hasLanguage(array $mapped): bool
    {
        return isset($mapped['lang']) || in_array('lang', array_column(J::pairs(J::attrs($mapped)), 0), true);
    }

    /**
     * C2-M-052, C2-M-054: why an attribute is dropped wherever it stands, or null for one the tree can keep.
     */
    public static function dropped(string $name, string $value): ?string
    {
        foreach (ImportTables::ATTRIBUTES as $row => [$match, $treatment]) {
            if ($treatment !== 'drop' || !($match === 'prefix' ? str_starts_with($name, $row) : $name === $row)) {
                continue;
            }

            return $match === 'prefix' ? 'an event handler' : 'a dropped attribute';
        }
        if ($name === 'dir') {
            return self::dir($value) !== null ? null : 'an invalid direction';
        }

        return self::isKey($name) || self::isCarrier($name) ? null : 'a name that is no key';
    }

    /**
     * C2-M-052: `ltr`, `rtl` or `auto` in any ASCII letter case, in lower case; null for another value.
     *
     * @param string|null $value
     *
     * @return string|null
     */
    public static function dir(?string $value): ?string
    {
        $value = $value === null ? null : strtolower($value);

        return $value !== null && isset(self::DIRS[$value]) ? $value : null;
    }

    /**
     * The authored attributes of an element, without `omit`, the reserved names (C2-H-186) and the names that C2-M-052
     * drops. With `alignStyle`, an exact alignment declaration is the key `align` (C2-M-075).
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param array<string> $omit
     * @param bool $alignStyle
     *
     * @return array<string, mixed> The fields `attrs`, `lang` and `dir` of the node.
     */
    public static function of(HtmlNode $node, ImportContext $context, array $omit = [], bool $alignStyle = false): array
    {
        $entries = [];
        $tag = $node->name;
        $supportsClasses = $tag === 'p' || $tag === 'div' || preg_match('/^h[1-6]$/D', $tag) === 1;
        $mapping = $supportsClasses
            ? $context->alignmentClasses?->mapped($node->attr('style'), $node->attr('align')) : null;
        $styleTakesPrecedence = $alignStyle && ($mapping !== null || self::alignOf($node->attr('style')) !== null);
        foreach ($node->attrs as $name => $value) {
            $name = (string)$name;
            if ($mapping !== null && $name === 'align') {
                if ($mapping['fromStyle']) {
                    $context->report($node, 'import-attribute-dropped', 'Align attribute dropped: style takes precedence');
                }

                continue;
            }
            if ($mapping !== null && $name === 'style' && $mapping['fromStyle']) {
                if ($mapping['restStyle'] !== null && $mapping['restStyle'] !== '') {
                    $entries[] = ['style', self::oneLine($node, 'style', $mapping['restStyle'], $context)];
                }

                continue;
            }
            $entry = self::authoredEntry($node, $name, $value, $omit, $styleTakesPrecedence, $alignStyle, $context);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }
        if ($mapping !== null) {
            $entries[] = ['class', $mapping['className']];
        }
        $out = [];
        $lang = $node->attr('lang');
        if ($lang !== null && self::isLanguageTag($lang)) {
            $out['lang'] = $lang;
        }
        $dir = self::dir($node->attr('dir'));
        if ($dir !== null) {
            $out['dir'] = $dir;
        }
        $attrs = self::attrsOf($entries);
        if ($attrs !== null) {
            $out['attrs'] = $attrs;
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param string $name
     * @param string $value
     * @param array<string> $omit
     * @param bool $styleTakesPrecedence
     * @param bool $alignStyle
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array{string, string}|null
     */
    private static function authoredEntry(
        HtmlNode $node,
        string $name,
        string $value,
        array $omit,
        bool $styleTakesPrecedence,
        bool $alignStyle,
        ImportContext $context,
    ): ?array {
        if ($node->isElement('img') && $name === $context->djotImageAlt) {
            return ['alt', $value];
        }
        if ($name === 'align' && $styleTakesPrecedence) {
            $context->report($node, 'import-attribute-dropped', 'Align attribute dropped: style takes precedence');

            return null;
        }
        $isField = $name === 'dir' || ($name === 'lang' && self::isLanguageTag($value));
        if (in_array($name, $omit, true) || $isField || self::isCarrier($name)) {
            if (!in_array($name, $omit, true) && self::isCarrier($name) && !self::readsCarrier($node, $name)) {
                $reason = $name === 'data-carve-source-level'
                    ? 'the element is no heading' : 'the element does not read this carrier';
                $context->ignoredCarrier($node, $name, $reason);
            }

            return null;
        }
        if (self::dropped($name, $value) !== null) {
            return null;
        }
        $align = $name === 'style' && $alignStyle ? self::alignOf($value) : null;

        if ($align !== null) {
            return ['align', $align];
        }

        return [$name, $name === 'class' ? $value : self::oneLine($node, $name, $value, $context)];
    }

    /**
     * C2-M-052: an attribute block and a link tail stand on one line, so each line break in a value is read as a space.
     */
    public static function oneLine(HtmlNode $node, string $name, string $value, ImportContext $context): string
    {
        if (strpbrk($value, "\n\r") === false) {
            return $value;
        }
        $id = spl_object_id($node);
        if (!isset($context->joinedValues[$id][$name])) {
            $context->report($node, 'import-whitespace-normalized', self::VALUE_REPORT . $name . ' read as a space');
            $context->joinedValues[$id][$name] = $node;
        }

        return str_replace(["\r\n", "\r", "\n"], ' ', $value);
    }

    /**
     * C2-M-075: the value of `text-align: VALUE;` as C2-H-015 reads it, trimmed and folded.
     */
    public static function alignOf(?string $style): ?string
    {
        if ($style === null || !str_starts_with($style, 'text-align: ') || !str_ends_with($style, ';')) {
            return null;
        }
        $value = strtolower(trim(substr($style, 12, -1), " \t\n\f\r"));

        return in_array($value, ['left', 'right', 'center'], true) ? $value : null;
    }

    /**
     * @param array<array{0: string, 1: string}> $entries
     *
     * @return array{id?: string, classes?: list<string>, keyValues?: list<array{string, string}>}|null
     */
    public static function attrsOf(array $entries): ?array
    {
        $attrs = [];
        foreach ($entries as [$key, $value]) {
            if ($key === 'id') {
                $attrs['id'] = $value;
            } elseif ($key === 'class') {
                $names = array_values(array_filter(preg_split('/[ \t\n\f\r]+/', $value) ?: [], static fn (string $s): bool => $s !== ''));
                if ($names !== []) {
                    $attrs['classes'] = array_merge($attrs['classes'] ?? [], $names);
                }
            } else {
                $attrs['keyValues'][] = [$key, $value];
            }
        }

        return $attrs === [] ? null : $attrs;
    }

    /**
     * The fields of `of()` with the classes `drop` removed, as the renderer adds them to every element of a kind.
     *
     * @param array<string, mixed> $mapped
     * @param array<string> $drop
     *
     * @return array<string, mixed>
     */
    public static function withoutClasses(array $mapped, array $drop): array
    {
        $attrs = J::attrs($mapped);
        if (!isset($attrs['classes'])) {
            return $mapped;
        }
        $classes = array_values(array_diff(J::classes($attrs), $drop));
        if ($classes === []) {
            unset($attrs['classes']);
        } else {
            $attrs['classes'] = $classes;
        }
        $mapped['attrs'] = $attrs;

        return self::tidy($mapped);
    }

    /**
     * The fields of `of()` without the keys `drop`, which the renderer derives from the node.
     *
     * @param array<string, mixed> $mapped
     * @param array<string> $drop
     *
     * @return array<string, mixed>
     */
    public static function withoutKeys(array $mapped, array $drop): array
    {
        $attrs = J::attrs($mapped);
        if (!isset($attrs['keyValues'])) {
            return $mapped;
        }
        $pairs = array_values(array_filter(J::pairs($attrs), static fn (array $p): bool => !in_array($p[0], $drop, true)));
        if ($pairs === []) {
            unset($attrs['keyValues']);
        } else {
            $attrs['keyValues'] = $pairs;
        }
        $mapped['attrs'] = $attrs;

        return self::tidy($mapped);
    }

    /**
     * The fields of `of()` with the keys of `map` renamed in place, unless the target key is there already
     * (C2-M-044, the reverse of C2-H-210).
     *
     * @param array<string, mixed> $mapped
     * @param array<string, string> $map
     *
     * @return array<string, mixed>
     */
    public static function renamedKeys(array $mapped, array $map): array
    {
        $attrs = J::attrs($mapped);
        if (!isset($attrs['keyValues'])) {
            return $mapped;
        }
        $pairs = J::pairs($attrs);
        $present = array_column($pairs, 0);
        foreach ($pairs as $i => [$key, $value]) {
            $target = $map[$key] ?? null;
            if ($target !== null && !in_array($target, $present, true)) {
                $pairs[$i] = [$target, $value];
            }
        }
        $attrs['keyValues'] = $pairs;
        $mapped['attrs'] = $attrs;

        return $mapped;
    }

    /**
     * @param array<string, mixed> $mapped
     *
     * @return array<string, mixed>
     */
    private static function tidy(array $mapped): array
    {
        if (isset($mapped['attrs']) && $mapped['attrs'] === []) {
            unset($mapped['attrs']);
        }

        return $mapped;
    }
}
