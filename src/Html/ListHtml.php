<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * HTML rendering methods for the mutable tree.
 *
 * @internal
 */
trait ListHtml
{
    /**
     * C2-H-029 to C2-H-037.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function list(Node $node, int $depth): string
    {
        $marker = is_array($node->f['marker'] ?? null) ? $node->f['marker'] : [];
        $ordered = ($marker['kind'] ?? 'bullet') === 'ordered';
        $tight = ($node->f['spacing'] ?? 'tight') !== 'loose';
        $structural = $ordered ? self::orderedAttributes($marker) : [];
        if ($this->o->roundtrip) {
            $structural = array_merge($structural, self::listCarriers($marker, $ordered, $tight, $node->children));
        }
        $task = false;
        $items = [];
        foreach ($node->children ?? [] as $item) {
            $task = $task || is_array($item->f['task'] ?? null);
            if ($item->type === 'list_item') {
                $items[] = $this->profile === null || $this->profile->allowsBlock($item, $depth + 1)
                    ? $this->item($item, $depth + 1, $tight, $ordered)
                    : (string)$this->block($item, $depth + 1);
            }
        }
        $tag = $ordered ? 'ol' : 'ul';
        $open = '<' . $tag . $this->attrs($node, $task ? ['task-list'] : [], [], $structural) . '>';
        if ($items === []) {
            // C2-H-008 keeps an empty line only in the containers it names; a list with no item is two lines.
            return $this->state->pad($depth) . $open . "\n" . $this->state->pad($depth) . '</' . $tag . '>';
        }

        return $this->container($open, '</' . $tag . '>', $items, $depth);
    }

    /**
     * C2-H-032, C2-H-033, C2-H-174: the checkbox, state, class and style of a task item.
     *
     * @param \MarkupCarve\Carve\Node $item
     * @param array<mixed> $task
     * @param bool $ordered
     *
     * @return array{0: string, 1: array<array{0: string, 1: string|null}>, 2: array<string>, 3: array{decl?: string, first?: bool}}
     */
    private function taskParts(Node $item, array $task, bool $ordered): array
    {
        $mark = PlainText::str($task['mark'] ?? ' ');
        $state = Tables::TASK_STATE_ATTRIBUTE[$mark] ?? null;
        $structural = $state !== null ? [['data-task-state', $state]] : [];
        $style = $ordered ? [] : ['decl' => 'list-style: none', 'first' => false];
        $label = [];
        $otherContent = false;
        $this->taskName ??= new TaskName($this->o, $this->doc);
        foreach ($this->taskName->blocks($item->children ?? []) as $child) {
            if ($child->type === 'paragraph' || $child->type === 'heading') {
                $label[] = PlainText::written($child->children ?? [], $this->o->smartTypography, $this->o->textQuotes());
                $otherContent = true;
            } elseif (!isset(self::SILENT[$child->type])) {
                $otherContent = true;
            }
        }
        $text = implode(' ', $label);
        if ($this->taskName->isBlank($text)) {
            $text = $this->taskName->fallback($item, $otherContent);
        }
        $box = '<input type="checkbox"' . ((Tables::TASK_CHECKED[$mark] ?? false) ? ' checked' : '') . ' disabled'
            . ' aria-label="' . Escape::attr($text) . '"' . ($this->o->xhtml ? ' /> ' : '> ');

        return [$box, $structural, ['task'], $style];
    }

    /**
     * C2-H-007, C2-H-032 to C2-H-035, C2-H-174.
     *
     * @param \MarkupCarve\Carve\Node $item
     * @param int $depth
     * @param bool $tight
     * @param bool $ordered
     *
     * @return string
     */
    private function item(Node $item, int $depth, bool $tight, bool $ordered): string
    {
        $f = $item->f;
        $task = is_array($f['task'] ?? null) ? $f['task'] : null;
        if ($task === null && $this->state->sourceLines === null && !isset($f['attrs']) && !isset($f['lang']) && !isset($f['dir'])) {
            $open = $this->state->pad($depth) . '<li>';
        } else {
            [$box, $structural, $base, $style] = $task !== null ? $this->taskParts($item, $task, $ordered) : ['', [], [], []];
            $open = $this->state->pad($depth) . '<li' . $this->attrs($item, $base, [], $structural, [], $style) . '>' . $box;
        }
        $visible = $this->visibleOf(iterator_to_array($this->documentBlocks($item->children ?? []), false));
        if ($visible === []) {
            return ($task === null ? rtrim($open, ' ') : $open) . '</li>';
        }
        [$first, $degradedTail, $rest] = $this->itemLead($visible, $depth, $tight);
        if ($first !== '' && $rest === [] && $degradedTail === []) {
            return $open . $first . '</li>';
        }
        [$lines, $kept] = $this->itemTail($rest, $degradedTail, $depth);
        if ($lines === [] && !$kept) {
            return ($first === '' && $task === null ? rtrim($open, ' ') : $open) . $first . '</li>';
        }
        if ($lines === []) {
            return $open . $first . "\n" . $this->state->pad($depth) . '</li>';
        }

        return $open . $first . "\n" . implode("\n", $lines) . "\n" . $this->state->pad($depth) . '</li>';
    }

    /**
     * The first line of an item, the degraded paragraphs that follow it and the blocks after them.
     *
     * @param array<\MarkupCarve\Carve\Node> $visible
     * @param int $depth
     * @param bool $tight
     *
     * @return array{0: string, 1: array<string>, 2: array<\MarkupCarve\Carve\Node>}
     */
    private function itemLead(array $visible, int $depth, bool $tight): array
    {
        $rest = $visible;
        // C2-H-165: a refused lead is laid out as the paragraphs it becomes; one that leaves no text is dropped.
        while (($texts = $this->degradedLead($rest, $depth + 1)) !== null) {
            [$degraded, $rest] = $texts;
            if ($degraded !== []) {
                $text = (string)array_shift($degraded);

                return [$tight ? $text : '<p>' . $text . '</p>', $degraded, $rest];
            }
        }
        $lead = $rest[0] ?? null;
        if (
            $lead !== null && self::paragraphLike($lead) && !self::hasFigureCaption($lead)
            && $this->allowed($lead, $depth + 1) && !$this->bareImage($lead)
        ) {
            $bare = $tight && $this->bareReadsBack($lead, $rest[1] ?? null);

            return [(string)$this->paragraph($lead, 0, $bare), [], array_slice($rest, 1)];
        }

        return ['', [], $rest];
    }

    /**
     * @param array<string> $texts Escaped paragraph contents.
     * @param int $depth
     *
     * @return array<string>
     */
    private static function paragraphLines(array $texts, int $depth): array
    {
        $pad = self::pad($depth);

        return array_map(static fn (string $text): string => $pad . '<p>' . $text . '</p>', $texts);
    }

    /**
     * The degraded paragraphs of the first block when the profile refuses it, and the blocks after it.
     *
     * @param array<\MarkupCarve\Carve\Node> $blocks
     * @param int $depth
     *
     * @return array{0: array<string>, 1: array<\MarkupCarve\Carve\Node>}|null
     */
    private function degradedLead(array $blocks, int $depth): ?array
    {
        if ($this->profile === null || $blocks === [] || $this->allowed($blocks[0], $depth)) {
            return null;
        }

        return [$this->profile->degradedParagraphs($blocks[0]), array_slice($blocks, 1)];
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $rest
     * @param array<string> $degradedTail
     * @param int $depth
     *
     * @return array{0: array<string>, 1: bool} The lines, and whether a block the profile keeps stands among them.
     */
    private function itemTail(array $rest, array $degradedTail, int $depth): array
    {
        $kept = $degradedTail !== [];
        $lines = self::paragraphLines($degradedTail, $depth + 1);
        foreach ($rest as $child) {
            if (!$this->allowed($child, $depth + 1)) {
                // C2-H-165: a degraded block that leaves no text is dropped, with no line of its own.
                $html = $this->block($child, $depth + 1);
            } else {
                $kept = true;
                $html = self::paragraphLike($child) && !self::hasFigureCaption($child)
                    ? $this->paragraph($child, $depth + 1, false)
                    : $this->block($child, $depth + 1);
            }
            if ($html !== null) {
                $kept = true;
                $lines[] = $html;
            }
        }

        return [$lines, $kept];
    }

    /**
     * C2-H-038 to C2-H-040.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function descriptionList(Node $node, int $depth): string
    {
        $lines = [];
        $pad = $this->state->pad($depth + 1);
        foreach ($node->children ?? [] as $child) {
            if ($child->type === 'definition_term') {
                $lines[] = $pad . '<dt' . $this->attrs($child) . '>' . $this->inline->leaf($child->children ?? [], $depth + 2) . '</dt>';
            } elseif ($child->type === 'definition_description') {
                $lines[] = $this->description($child, $depth + 1);
            }
        }

        return $this->container('<dl' . $this->attrs($node) . '>', '</dl>', $lines, $depth);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function description(Node $node, int $depth): string
    {
        $open = '<dd' . $this->attrs($node) . '>';
        $visible = $this->visibleOf(iterator_to_array($this->documentBlocks($node->children ?? []), false));
        if ($visible === []) {
            return $this->state->pad($depth) . $open . '</dd>';
        }
        if (
            count($visible) === 1 && self::paragraphLike($visible[0]) && !self::hasFigureCaption($visible[0])
            && $this->allowed($visible[0], $depth + 1) && !$this->bareImage($visible[0])
        ) {
            return $this->state->pad($depth) . $open . $this->paragraph($visible[0], 0, $this->bareReadsBack($visible[0], null)) . '</dd>';
        }
        $texts = count($visible) === 1 ? $this->degradedLead($visible, $depth + 1) : null;
        if ($texts !== null && count($texts[0]) === 1) {
            return $this->state->pad($depth) . $open . $texts[0][0] . '</dd>';
        }
        if ($texts !== null) {
            return $this->container($open, '</dd>', self::paragraphLines($texts[0], $depth + 1), $depth);
        }

        return $this->container($open, '</dd>', $this->blocks($node->children ?? [], $depth + 1), $depth);
    }

    /**
     * Title and label paragraphs of a div, an admonition and a directive (C2-H-042, C2-H-154).
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param string|null $titleId
     *
     * @return array<string>
     */
    public function titleAndLabel(Node $node, int $depth, ?string $titleId): array
    {
        $out = [];
        $title = $node->f['title'] ?? null;
        if (is_array($title)) {
            $id = $titleId !== null ? ' id="' . Escape::attr($this->o->idPrefix . $titleId) . '"' : '';
            $out[] = $this->state->pad($depth) . '<p class="admonition-title"' . $id . '>'
                . $this->inline->leaf(PlainText::nodes($title), $depth + 1) . '</p>';
        }
        $label = $node->f['groupLabel'] ?? null;
        if (is_string($label)) {
            $out[] = $this->state->pad($depth) . '<p class="div-label">' . Escape::text($label) . '</p>';
        }

        return $out;
    }
}
