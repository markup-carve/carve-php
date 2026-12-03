<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Options;

/**
 * C2-H-185: the references of a finished tree whose carrier is ignored after all, since no source spells their key.
 */
final class InlinedReferences
{
    /**
     * C2-H-185: a reference whose key needs a definition that no label spells is inline. Run on the finished tree, since a
     * key that finds a heading needs none (C2-H-198).
     *
     * @param-out array<array<string, mixed>> $children
     *
     * @param array<array<string, mixed>> $children
     * @param array<array<string, mixed>> $definitions
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array<array<string, mixed>> The definitions that stay.
     */
    public static function bracketKeys(array &$children, array $definitions, ImportContext $context): array
    {
        $keys = [];
        $kept = [];
        foreach ($definitions as $definition) {
            $key = J::str($definition, 'key');
            if (ReferenceKeys::undefinable($key)) {
                $keys[$key] = true;
            } else {
                $kept[] = $definition;
            }
        }
        if ($keys === []) {
            return $definitions;
        }
        $found = [];
        ReferenceForms::collect([$children, $context->footnotes], $found);
        $inlined = [];
        foreach ($found as $node) {
            $id = $node['_referenceFormCarrier'] ?? null;
            if (is_int($id) && isset($keys[J::str($node, 'key')])) {
                $inlined[$id] = $context->referenceForms[$id];
            }
        }
        $blocks = $children;
        $footnotes = $context->footnotes;
        self::apply($blocks, $inlined, $context);
        self::rewrite($footnotes, $inlined, $context);
        $children = ReferenceForms::checkedBlocks($blocks);
        $context->footnotes = ReferenceForms::checkedBlocks($footnotes);

        return $kept;
    }

    /**
     * Each node is an inline link or image with its own destination (C2-M-091).
     *
     * @param array<mixed> $values
     * @param array<int, \MarkupCarve\Carve\Import\HtmlNode> $inlined The elements by the id of their node.
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    public static function apply(array &$values, array $inlined, ImportContext $context): void
    {
        // A reference split at the line ends of a stanza is one element.
        $reported = [];
        foreach ($inlined as $element) {
            if (!isset($reported[spl_object_id($element)])) {
                $context->ignoredCarrier($element, 'data-carve-ref', ReferenceKeys::UNSPELLABLE);
                if ($element->name === 'img' || UrlPolicy::passes($element->attr('href') ?? 'javascript:', Options::from([]))) {
                    Destinations::title($element, $context);
                }
            }
            $reported[spl_object_id($element)] = true;
        }
        if ($inlined !== []) {
            self::rewrite($values, $inlined, $context);
        }
    }

    /**
     * @param array<mixed> $values
     * @param array<int, \MarkupCarve\Carve\Import\HtmlNode> $inlined
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    private static function rewrite(array &$values, array $inlined, ImportContext $context): void
    {
        $unwrapped = [];
        foreach ($values as $index => &$value) {
            if (!is_array($value)) {
                continue;
            }
            $lost = self::settleRole($value, $inlined);
            // A nested link unwraps before the one around it.
            self::rewrite($value, $inlined, $context);
            if ($lost && isset($value['caption'])) {
                $value = self::captionedText($value);
            }
            $element = self::elementOf($value, $inlined);
            if ($element !== null) {
                $value = self::inlined($value, $element, $context);
                $content = self::withoutDestination($value, $element, $context);
                if ($content !== null) {
                    $unwrapped[$index] = $content;
                }
            }
        }
        unset($value);
        if ($unwrapped === []) {
            return;
        }
        $out = [];
        foreach (J::nodes(['children' => $values]) as $index => $node) {
            array_push($out, ...$unwrapped[$index] ?? [$node]);
        }
        $values = Whitespace::coalesce($out);
    }

    /**
     * @param mixed $node
     * @param array<int, \MarkupCarve\Carve\Import\HtmlNode> $inlined
     */
    private static function elementOf(mixed $node, array $inlined): ?HtmlNode
    {
        $id = is_array($node) ? $node['_referenceFormCarrier'] ?? null : null;

        return is_int($id) ? $inlined[$id] ?? null : null;
    }

    /**
     * C2-H-020: an inline image alone in a paragraph is a block image, which its shortcut form could not spell (C2-B-197);
     * the alt text of a denied one is none.
     *
     * @param array<mixed> $parent
     * @param array<int, \MarkupCarve\Carve\Import\HtmlNode> $inlined
     *
     * @return bool Whether the paragraph loses its image.
     */
    private static function settleRole(array &$parent, array $inlined): bool
    {
        $children = $parent['children'] ?? null;
        if (($parent['type'] ?? null) !== 'paragraph' || !is_array($children) || count($children) !== 1) {
            return false;
        }
        $only = $children[0];
        $element = self::elementOf($only, $inlined);
        if (!is_array($only) || ($only['type'] ?? null) !== 'image' || $element === null) {
            return false;
        }
        if (!self::staysImage($only, $element)) {
            unset($parent['role']);

            return true;
        }
        if (($only['refForm'] ?? null) === 'shortcut') {
            $parent['role'] ??= 'image';
        }

        return false;
    }

    /**
     * A paragraph of text takes no caption, so a figure group holds it.
     *
     * @param array<mixed> $paragraph
     *
     * @return array<mixed>
     */
    private static function captionedText(array $paragraph): array
    {
        $text = J::nodes(['children' => $paragraph['children'] ?? []]);
        $paragraph['type'] = 'figure_group';
        $paragraph['children'] = $text === [] ? [] : [['type' => 'paragraph', 'children' => $text]];

        return $paragraph;
    }

    /**
     * C2-M-050: an absent `src` keeps the image; only a denied one falls back to its alt text (C2-M-051).
     *
     * @param array<mixed> $image
     * @param \MarkupCarve\Carve\Import\HtmlNode $element
     */
    private static function staysImage(array $image, HtmlNode $element): bool
    {
        return isset($image['src']) || !$element->has('src');
    }

    /**
     * The title of a reference is that of its definition (C2-H-141), so it comes back from the element.
     *
     * @param array<mixed> $node
     * @param \MarkupCarve\Carve\Import\HtmlNode $element
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array<mixed>
     */
    private static function inlined(array $node, HtmlNode $element, ImportContext $context): array
    {
        unset($node['_referenceFormCarrier'], $node['key'], $node['namespace'], $node['refForm']);
        // The tree has the destination of the definition here (C2-H-192).
        $field = $node['type'] === 'link' ? 'href' : 'src';
        if (is_string($node[$field] ?? null)) {
            $node[$field] = Destinations::spelled($element->attr($field) ?? $node[$field]);
        }
        $title = $element->attr('title');
        if ($title === null) {
            return $node;
        }
        if ($node['type'] === 'image' || isset($node['href'])) {
            $node['tooltip'] = Destinations::title($element, $context);

            return $node;
        }
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $attrs['keyValues'] = [...is_array($attrs['keyValues'] ?? null) ? $attrs['keyValues'] : [], ['title', $title]];
        $node['attrs'] = $attrs;

        return $node;
    }

    /**
     * C2-M-050, C2-M-051: a link with no destination is its content and a denied image its alt text; null for another node.
     *
     * @param array<mixed> $node
     * @param \MarkupCarve\Carve\Import\HtmlNode $element
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array<array<string, mixed>>|null
     */
    private static function withoutDestination(array $node, HtmlNode $element, ImportContext $context): ?array
    {
        if ($node['type'] === 'link') {
            return isset($node['href']) ? null : InlineCarriers::spanOf(
                array_intersect_key($node, ['attrs' => true, 'lang' => true, 'dir' => true]),
                J::nodes($node),
            );
        }
        if (self::staysImage($node, $element)) {
            return null;
        }
        // The first reading of the image reported its losses.
        $diagnostics = $context->diagnostics;
        $fallback = InlineCarriers::deniedImage($element, isset($node['longDescription']), $context);
        $context->diagnostics = $diagnostics;

        return Breaks::withoutSources(Whitespace::withoutSources($fallback), $context);
    }
}
