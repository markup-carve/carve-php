<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * Keep an authored task name when a profile replaces later blocks with paragraphs.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
final readonly class DiffTaskLabels
{
    /**
     * @var array<string, string>
     */
    private array $names;

    /**
     * @param \MarkupCarve\Carve\Node $view
     * @param array<string, mixed> $options
     */
    public function __construct(Node $view, array $options)
    {
        $names = [];
        $taskName = new TaskName(EngineOptions::from($options, ['render']));
        $pending = [$view];
        while (($node = array_pop($pending)) !== null) {
            if ($node->type === 'list_item' && isset($node->f['task'])) {
                $names[self::nodeKey($node)] = self::name($node, $taskName);
            }
            array_push($pending, ...array_reverse(Walk::kids($node)));
        }
        $this->names = $names;
    }

    /**
     * @phpstan-param DiffNode $node
     *
     * @param string $html
     * @param array<mixed> $node
     */
    public function restore(string $html, array $node): string
    {
        if ($this->names === [] || !str_contains($html, 'type="checkbox"')) {
            return $html;
        }
        $names = [];
        $pending = [$node];
        while ($pending !== []) {
            $at = array_pop($pending);
            if ($at['type'] === 'list_item' && isset($at['task'])) {
                $key = self::arrayKey($at);
                $names[] = $this->names[$key] ?? null;
            }
            array_push($pending, ...array_reverse($at['children'] ?? []));
        }
        $index = 0;

        return preg_replace_callback(
            '/(<input\b[^>]*\btype="checkbox"[^>]*\baria-label=")[^"]*(")/',
            static function (array $match) use ($names, &$index): string {
                $name = $names[$index++] ?? null;

                return $name === null ? $match[0] : $match[1] . Escape::attr($name) . $match[2];
            },
            $html,
        ) ?? $html;
    }

    private static function name(Node $item, TaskName $taskName): string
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

    private static function nodeKey(Node $node): string
    {
        if ($node->start < 0) {
            $first = $node->children[0] ?? null;
            $task = $node->f['task'] ?? null;
            $mark = is_array($task) && is_string($task['mark'] ?? null) ? $task['mark'] : '';

            return 'text:' . $mark . ':'
                . ($first?->type === 'paragraph' ? PlainText::written($first->children ?? []) : '');
        }

        return $node->start . ':' . $node->end . ':' . ($node->file ?? '');
    }

    /**
     * @phpstan-param DiffNode $node
     *
     * @param array<mixed> $node
     */
    private static function arrayKey(array $node): string
    {
        $pos = $node['pos'] ?? null;
        if (!is_array($pos) || !is_int($pos['startOffset'] ?? null) || !is_int($pos['endOffset'] ?? null)) {
            $first = $node['children'][0] ?? null;
            $paragraph = is_array($first) && $first['type'] === 'paragraph'
                ? TreeDecoder::fromArray($first) : null;

            return 'text:' . ($node['task']['mark'] ?? '') . ':'
                . ($paragraph === null ? '' : PlainText::written($paragraph->children ?? []));
        }

        return $pos['startOffset'] . ':' . $pos['endOffset'] . ':' . ($pos['file'] ?? '');
    }
}
