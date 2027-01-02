<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Generator;
use MarkupCarve\Carve\EngineOptions as Options;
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
    /**
     * C2-I-122: Unicode White_Space.
     *
     * @var string
     */
    private const WHITE_SPACE = '[\t-\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

    /**
     * A comment gives no text, and a definition that an include brought into the item is no block of it.
     *
     * @var array<string, true>
     */
    private const NO_TEXT = [
        'comment' => true,
        'footnote' => true,
        'citation_definition' => true,
        'snippet_definition' => true,
    ];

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
        // Every non-ASCII White_Space character begins with one of these UTF-8 bytes.
        if (strcspn($text, "\xC2\xE1\xE2\xE3") === strlen($text)) {
            return false;
        }

        return $this->trim($text) === '';
    }

    /**
     * The text without Unicode White_Space at its ends (C2-I-122); a U+FEFF inside the source is content (C2-B-165).
     */
    public function trim(string $text): string
    {
        return preg_replace(['/\A' . self::WHITE_SPACE . '+/u', '/' . self::WHITE_SPACE . '+\z/u'], '', $text)
            ?? trim($text, " \t\n\v\f\r");
    }

    /**
     * C2-N-075: the blocks with each expanded include read as its children.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return \Generator<\MarkupCarve\Carve\Node>
     */
    public function blocks(array $nodes): Generator
    {
        foreach ($nodes as $node) {
            if ($node->type === 'include' && $node->children !== null) {
                yield from $this->blocks($node->children);
            } else {
                yield $node;
            }
        }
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
            if (isset(self::NO_TEXT[$node->type])) {
                continue;
            }
            $title = $this->title($node);
            if ($title !== '') {
                $parts[] = $title;
            }
            if (in_array($node->type, ['paragraph', 'heading', 'definition_term', 'cell_paragraph', 'line', 'leaf_extension'], true)) {
                $text = $this->trim($this->written($node->children ?? []));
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
        return $this->trim($this->written($node->titleNodes()));
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    public function written(array $nodes): string
    {
        return PlainText::written($nodes, $this->options->smartTypography, $this->options->textQuotes());
    }
}
