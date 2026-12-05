<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * The accessible name of a task checkbox (C2-H-032, C2-H-174).
 *
 * @internal
 */
final class TaskName
{
    public function __construct(private Options $options)
    {
    }

    public function fallback(Node $item, bool $otherContent): string
    {
        $name = $otherContent ? $this->descendants($item) : '';
        if ($name !== '') {
            return $name;
        }

        $fallback = $this->options->label('task');

        return trim($fallback) === '' ? 'Task' : $fallback;
    }

    private function descendants(Node $item): string
    {
        $parts = [];
        $stack = array_reverse($item->children ?? []);
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node->type === 'comment') {
                continue;
            }
            $title = $this->title($node);
            if ($title !== '') {
                $parts[] = $title;
            }
            if (in_array($node->type, ['paragraph', 'heading', 'definition_term', 'cell_paragraph', 'line', 'leaf_extension'], true)) {
                $text = trim(PlainText::written($node->children ?? []));
                if ($text !== '') {
                    $parts[] = $text;
                }

                continue;
            }
            $children = Walk::kids($node);
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $stack[] = $children[$i];
            }
        }

        return implode(' ', $parts);
    }

    private function title(Node $node): string
    {
        $values = $node->f['title'] ?? null;
        if (!is_array($values)) {
            return '';
        }
        $nodes = [];
        foreach ($values as $value) {
            if ($value instanceof Node) {
                $nodes[] = $value;
            }
        }

        return trim(PlainText::written($nodes));
    }
}
