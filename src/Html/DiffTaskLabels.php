<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * Carry an authored task name through a profile-form diff without adding an interchange field.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final readonly class DiffTaskLabels
{
    public function name(Node $item, TaskName $taskName): string
    {
        $label = [];
        $other = false;
        foreach ($item->children ?? [] as $child) {
            if ($child->type === NodeType::Paragraph->value || $child->type === NodeType::Heading->value) {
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
     * @param array<string, Json> $wire
     */
    public function embed(Node $form, array &$wire): void
    {
        $name = $form->layout['diffTaskName'] ?? null;
        if ($form->type === NodeType::ListItem->value && is_string($name)) {
            $wire['diffTaskName'] = $name;
        }
        foreach ($form->children ?? [] as $index => $child) {
            if (isset($wire['children'][$index])) {
                $this->embed($child, $wire['children'][$index]);
            }
        }
    }

    /**
     * @phpstan-param DiffNode $node
     *
     * @param string $html
     * @param array<string, Json> $node
     */
    public function restore(string $html, array $node): string
    {
        if (!str_contains($html, 'type="checkbox"')) {
            return $html;
        }
        $names = [];
        $pending = [$node];
        while ($pending !== []) {
            $at = array_pop($pending);
            if ($at['type'] === NodeType::ListItem->value && isset($at['task'])) {
                $names[] = $at['diffTaskName'] ?? null;
            }
            array_push($pending, ...array_reverse($at['children'] ?? []));
        }
        $index = 0;

        return preg_replace_callback(
            '/(<input\b[^>]*\btype="checkbox"[^>]*\baria-label=")[^"]*(")/',
            static function ($match) use ($names, &$index): string {
                $name = $names[$index++] ?? null;

                return is_string($name) ? $match[1] . Escape::attr($name) . $match[2] : $match[0];
            },
            $html,
        ) ?? $html;
    }

    /**
     * Remove the private name before the tree is read as interchange data.
     *
     * @phpstan-param DiffNode $node
     *
     * @phpstan-return DiffNode
     *
     * @param array<string, Json> $node
     *
     * @return array<string, Json>
     */
    public static function strip(array $node): array
    {
        unset($node['diffTaskName']);
        if (isset($node['children'])) {
            foreach ($node['children'] as $index => $child) {
                $node['children'][$index] = self::strip($child);
            }
        }

        return $node;
    }
}
