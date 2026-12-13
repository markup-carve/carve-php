<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Lint\Support;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Resolve\WalkView;

/**
 * The accessible name of a task checkbox (C2-H-032, C2-H-174).
 *
 * @internal
 */
final class TaskName
{
    private WalkView $walkView;

    public function __construct(private Options $options, ?Node $document = null)
    {
        $this->walkView = new WalkView($options->rendered);
        if ($document !== null) {
            $this->declare($document);
        }
    }

    public function declare(Node $document): void
    {
        $this->walkView->declare($document);
    }

    public function isBlank(string $text): bool
    {
        if (trim($text, " \t\n\v\f\r") === '') {
            return true;
        }
        // Every non-ASCII JS whitespace character begins with one of these UTF-8 bytes.
        if (strcspn($text, "\xC2\xE1\xE2\xE3\xEF") === strlen($text)) {
            return false;
        }

        return Support::trim($text) === '';
    }

    public function fallback(Node $item, bool $otherContent): string
    {
        $name = $otherContent ? $this->descendants($item) : '';

        return $name !== '' ? $name : $this->label();
    }

    /**
     * The `task` label, or `Task` when the label is blank.
     */
    public function label(): string
    {
        $fallback = $this->options->label('task');
        if ($fallback === 'Task') {
            return $fallback;
        }

        return $this->isBlank($fallback) ? 'Task' : $fallback;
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
                $text = Support::trim($this->written($node->children ?? []));
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
            $children = Walk::kids($node, $this->walkView);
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

        return Support::trim($this->written($nodes));
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    public function written(array $nodes): string
    {
        return PlainText::written($nodes, $this->options->smartTypography, $this->options->textQuotes());
    }
}
