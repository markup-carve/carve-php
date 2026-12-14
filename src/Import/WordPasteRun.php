<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * One sibling run of Word clipboard list rows.
 *
 * @internal
 */
final class WordPasteRun
{
    /**
     * @var array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    public array $output = [];

    /**
     * @var array<\MarkupCarve\Carve\Import\WordPasteFrame>
     */
    private array $frames = [];

    private ?int $baseLevel = null;

    public function __construct(private readonly bool $rawHtml)
    {
    }

    public function add(HtmlNode $child, ?WordPasteItem $info, ?WordPasteItem $next): void
    {
        if ($info === null) {
            $this->other($child);

            return;
        }
        WordPaste::dropMarker($child);
        $this->baseLevel ??= $info->level;
        $level = min(max(1, $info->level - $this->baseLevel + 1), count($this->frames) + 1);
        $previous = $this->frames[$level - 1] ?? null;
        $hint = ($previous?->key === $info->key ? $previous->style : null) ?? WordPasteMarkers::hint($info, $next);
        $resolved = WordPasteMarkers::resolve($info, $hint);
        $this->frames = array_slice($this->frames, 0, $level);
        $frame = $this->frame($resolved, $level);
        $item = $this->listItem($child);
        $frame->list->append($item);
        $frame->last = $item;
        $frame->next = $resolved->start === null ? null : $resolved->start + 1;
    }

    private function other(HtmlNode $child): void
    {
        if ($this->frames !== [] && $child->isBlank()) {
            return;
        }
        if ($this->frames !== [] && $child->isComment()) {
            if ($this->rawHtml) {
                $this->frames = [];
                $this->baseLevel = null;
            }
            $this->output[] = $child;

            return;
        }
        $this->frames = [];
        $this->baseLevel = null;
        $this->output[] = $child;
    }

    private function frame(WordPasteItem $info, int $level): WordPasteFrame
    {
        $existing = $this->frames[$level - 1] ?? null;
        if ($existing !== null && $existing->continues($info)) {
            return $existing;
        }
        $attrs = [];
        if ($info->tag === 'ol' && $info->start !== null && $info->start !== 1) {
            $attrs['start'] = (string)$info->start;
        }
        if ($info->style !== null) {
            $attrs['type'] = $info->style;
        }
        if ($info->delimiter === ')') {
            $attrs['data-delim'] = ')';
        }
        $list = new HtmlNode(HtmlNode::ELEMENT, $info->tag, $attrs);
        $owner = $this->frames[$level - 2]->last ?? null;
        if ($owner === null) {
            $this->output[] = $list;
        } else {
            $owner->append($list);
        }
        $frame = new WordPasteFrame($list, $info->key, $info->tag, $info->style, $info->delimiter);
        $this->frames[$level - 1] = $frame;

        return $frame;
    }

    private function listItem(HtmlNode $block): HtmlNode
    {
        $item = new HtmlNode(HtmlNode::ELEMENT, 'li', $block->name === 'p' ? $block->attrs : []);
        if ($block->name === 'p') {
            foreach ($block->children as $child) {
                $item->append($child);
            }
            WordPaste::cleanAttrs($item);
        } else {
            WordPaste::cleanAttrs($block);
            $item->append($block);
        }

        return $item;
    }
}
