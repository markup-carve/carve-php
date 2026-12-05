<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * carve#7250: C2-M-052 keeps the attributes of a `<br>` on its hard break. Where the import removes the break instead,
 * it reports what it dropped (C2-M-082), at the `<br>` the break was read from.
 *
 * @internal
 */
final class Breaks
{
    /**
     * The `<br>` an attributed hard break was read from, removed again once the tree is read (`strip()`).
     *
     * @var string
     */
    public const SOURCE = "\0br";

    /**
     * Marks the span a denied image falls back to, whose alt text is trimmed at a block edge; removed by `strip()` too.
     *
     * @var string
     */
    public const FALLBACK = "\0fallback";

    /**
     * @return array<string, mixed>
     */
    public static function of(HtmlNode $node, ImportContext $context): array
    {
        if ($node->attrs === []) {
            return ['type' => 'hard_break'];
        }
        $break = ['type' => 'hard_break'] + Attrs::of($node, $context);
        if (count($break) > 1) {
            $break[self::SOURCE] = $node;
            $context->breakSources = true;
        }

        return $break;
    }

    /**
     * @param array<string, mixed> $break
     * @param \MarkupCarve\Carve\Import\HtmlNode $fallback
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    public static function reportDropped(array $break, HtmlNode $fallback, ImportContext $context): void
    {
        if ($break['type'] !== 'hard_break') {
            return;
        }
        $source = $break[self::SOURCE] ?? null;
        $at = $source instanceof HtmlNode ? $source : $fallback;
        foreach (self::attributeNames($break) as $name) {
            $context->report($at, 'import-attribute-dropped', 'Attribute ' . $name . ' of br dropped');
        }
    }

    /**
     * A `<br>` the import leaves no hard break for drops what C2-M-052 would have kept on it.
     */
    public static function reportAttributes(HtmlNode $node, ImportContext $context): void
    {
        foreach ($node->attrs as $name => $value) {
            $name = (string)$name;
            if (!Attrs::isCarrier($name) && Attrs::dropped($name, $value) === null) {
                $context->report($node, 'import-attribute-dropped', 'Attribute ' . $name . ' of br dropped');
            }
        }
    }

    /**
     * The nodes without the `<br>` sources of `of()`.
     *
     * @param array<array<string, mixed>> $nodes
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array<array<string, mixed>>
     */
    public static function withoutSources(array $nodes, ImportContext $context): array
    {
        if (!$context->breakSources) {
            return $nodes;
        }
        self::strip($nodes);

        return J::nodes(['children' => $nodes]);
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return bool Whether a source was removed.
     */
    private static function strip(array &$nodes): bool
    {
        $changed = false;
        if (isset($nodes[self::SOURCE]) || isset($nodes[self::FALLBACK])) {
            unset($nodes[self::SOURCE], $nodes[self::FALLBACK]);
            $changed = true;
        }
        foreach ($nodes as $key => $value) {
            if (is_array($value) && self::strip($value)) {
                $nodes[$key] = $value;
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $break
     *
     * @return array<string>
     */
    private static function attributeNames(array $break): array
    {
        $names = isset($break['lang']) ? ['lang'] : [];
        if (isset($break['dir'])) {
            $names[] = 'dir';
        }
        $attrs = J::attrs($break);
        if (isset($attrs['id'])) {
            $names[] = 'id';
        }
        if (isset($attrs['classes'])) {
            $names[] = 'class';
        }
        foreach (J::pairs($attrs) as [$key]) {
            $names[] = $key;
        }

        return $names;
    }
}
