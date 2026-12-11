<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * Carry an authored task name through a profile-form diff without adding an interchange field.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
final readonly class DiffTaskLabels
{
    public static function name(Node $item, TaskName $taskName): string
    {
        $label = [];
        $other = false;
        foreach ($item->children ?? [] as $child) {
            if ($child->type === 'paragraph' || $child->type === 'heading') {
                $label[] = PlainText::written($child->children ?? []);
                $other = true;
            } elseif (HtmlRenderer::visible($child)) {
                $other = true;
            }
        }
        $text = implode(' ', $label);

        return $taskName->isBlank($text) ? $taskName->fallback($item, $other) : $text;
    }

    /**
     * @phpstan-param DiffNode $wire
     *
     * @param \MarkupCarve\Carve\Node $form
     * @param array<mixed> $wire
     */
    public static function embed(Node $form, array &$wire): void
    {
        $name = $form->layout['diffTaskName'] ?? null;
        if ($form->type === 'list_item' && is_string($name)) {
            $wire['diffTaskName'] = $name;
        }
        foreach ($form->children ?? [] as $index => $child) {
            if (isset($wire['children'][$index])) {
                self::embed($child, $wire['children'][$index]);
            }
        }
    }

    /**
     * @phpstan-param DiffNode $node
     *
     * @param string $html
     * @param array<mixed> $node
     */
    public static function restore(string $html, array $node): string
    {
        if (!str_contains($html, 'type="checkbox"')) {
            return $html;
        }
        $names = [];
        $pending = [$node];
        while ($pending !== []) {
            $at = array_pop($pending);
            if ($at['type'] === 'list_item' && isset($at['task'])) {
                $names[] = $at['diffTaskName'] ?? null;
            }
            array_push($pending, ...array_reverse($at['children'] ?? []));
        }
        $index = 0;

        return preg_replace_callback(
            '/(<input\b[^>]*\btype="checkbox"[^>]*\baria-label=")[^"]*(")/',
            static function (array $match) use ($names, &$index): string {
                $name = $names[$index++] ?? null;

                return is_string($name) ? $match[1] . Escape::attr($name) . $match[2] : $match[0];
            },
            $html,
        ) ?? $html;
    }

    /**
     * Remove the private name before the tree is read as interchange data.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    public static function strip(array $node): array
    {
        unset($node['diffTaskName']);
        if (isset($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as $index => $child) {
                if (is_array($child)) {
                    $node['children'][$index] = self::strip($child);
                }
            }
        }

        return $node;
    }
}
