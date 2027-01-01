<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;

/**
 * Block layout and structure steps of the array-backed render diff.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Step from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
trait DiffRendererBlocks
{
    /**
     * captionDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param string $html
     * @param array<string, Json> $old
     * @param array<string, Json> $next
     */
    private function captionDiff(string $html, array $old, array $next): string
    {
        $a = $old['caption']['children'][0]['children'] ?? null;
        $b = $next['caption']['children'][0]['children'] ?? null;
        if ($a === null || $b === null) {
            return $html;
        }
        $table = $next['type'] === NodeType::Table->value;
        // The caption of a table stands before its cells, any other last in its figure, on a line of its own.
        $open = $table ? strpos($html, '<caption') : strrpos($html, "\n  <figcaption");
        $start = $open === false ? false : strpos($html, '>', $open);
        $end = $table ? strpos($html, '</caption>') : strrpos($html, '</figcaption>');
        if ($start === false || $end === false || $end < $start) {
            return $html;
        }

        return substr($html, 0, $start + 1) . $this->inlineSteps($a, $b) . substr($html, $end);
    }

    /**
     * blockStep diff rendering step.
     *
     * @phpstan-param Step $step
     *
     * @param array<string, Json> $step
     * @param bool $inner
     */
    private function blockStep(array $step, bool $inner = false): string
    {
        if ($step['kind'] === 'old') {
            return $this->markup->mark('old', $this->fragment(
                $step['old'],
                true,
                inner: $inner,
                taskNames: !$inner && $step['old']['type'] === NodeType::ListNode->value,
            ), true);
        }
        if ($step['kind'] === 'new') {
            return $this->markup->mark('new', $this->fragment(
                $step['next'],
                inner: $inner,
                taskNames: !$inner && $step['next']['type'] === NodeType::ListNode->value,
            ), true);
        }
        $old = $step['old'];
        $next = $step['next'];
        $before = $this->fragment($old, true, inner: $inner, taskNames: $old['type'] === NodeType::ListNode->value);
        $after = $this->fragment($next, inner: $inner, taskNames: $next['type'] === NodeType::ListNode->value);
        if ($step['kind'] === 'same' && $this->markup->inert($before) === $this->markup->inert($after)) {
            return $after;
        }
        if (
            ($step['kind'] === 'same' || $this->isProfiled())
            && $this->markup->inert($this->fragment($old, false, true, $inner)) === $this->markup->inert($after)
        ) {
            return $after;
        }

        return $this->inFiles($old, $next, fn (): string => $this->pairedBlock($old, $next, $before, $after));
    }

    /**
     * pairedBlock diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<string, Json> $old
     * @param array<string, Json> $next
     * @param string $before
     * @param string $after
     */
    private function pairedBlock(array $old, array $next, string $before, string $after): string
    {
        if (
            in_array($next['type'], [NodeType::Paragraph->value, NodeType::Heading->value, NodeType::CellParagraph->value], true)
            && isset($old['children'], $next['children'])
        ) {
            // C2-H-019: a paragraph that writes nothing has no element for the marks.
            if ($after === '') {
                return $this->markup->replaced($before, $after);
            }
            if (str_starts_with($after, '<figure') || str_starts_with($after, '<img')) {
                return self::equal($old['children'], $next['children']) && $this->markup->sameImage($before, $after)
                    ? $this->captionDiff($after, $old, $next) : $this->markup->replaced($before, $after);
            }

            $body = $this->markup->replaceText($after, $this->inlineSteps($old['children'], $next['children']));

            return $this->captionDiff($body, $old, $next);
        }
        if ($next['type'] === NodeType::BlockQuote->value) {
            return $this->captionDiff($this->quoteDiff($old, $next, $after), $old, $next);
        }
        if ($next['type'] === NodeType::ListNode->value) {
            return $this->listDiff($old, $next, $after);
        }
        if ($next['type'] === NodeType::Table->value) {
            return $this->captionDiff($this->tableDiff($old, $next, $after), $old, $next);
        }
        if ($next['type'] === NodeType::DefinitionList->value) {
            return $this->definitionDiff($old, $next, $after);
        }

        return $this->markup->replaced($before, $after);
    }

    /**
     * quoteDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function quoteDiff(array $old, array $next, string $html): string
    {
        $a = $this->oldDefinitions->inPlace($old['children'] ?? []);
        $b = $this->nextDefinitions->inPlace($next['children'] ?? []);
        $text = preg_match('/^<blockquote\b[^>]*><p\b/', $html) === 1 ? $this->loneText($a, $b) : null;
        if ($text !== null) {
            return $this->markup->replaceText($html, $text);
        }
        $start = strpos($html, '<blockquote');
        $open = $start === false ? false : strpos($html, '>', $start);
        $close = strrpos($html, '</blockquote>');
        if ($open === false || $close === false) {
            return $html;
        }
        $body = $this->blockSteps($a, $b);
        preg_match('/(?:^|\n)( *)$/', substr($html, 0, $start), $indent);
        $level = intdiv(strlen($indent[1] ?? ''), 2);
        $inner = $body === '' ? "\n" : "\n" . $this->markup->indent($body, $level + 1) . "\n" . str_repeat('  ', $level);

        return substr($html, 0, $open + 1) . $inner . substr($html, $close);
    }

    /**
     * itemHtml diff rendering step.
     *
     * @phpstan-param DiffNode $item
     * @phpstan-param DiffNode $list
     *
     * @param array<mixed> $list
     * @param array<mixed> $item
     * @param bool $deleted
     * @param bool $oldLive
     */
    private function itemHtml(array $list, array $item, bool $deleted, bool $oldLive = false): string
    {
        $list['children'] = [$item];
        $html = $this->fragment($list, $deleted, $oldLive, taskNames: true);
        $start = strpos($html, '<li');
        $end = strrpos($html, '</li>');

        return $start === false || $end === false ? '' : $this->markup->indent(substr($html, $start, $end + 5 - $start), -1);
    }

    /**
     * listDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function listDiff(array $old, array $next, string $html): string
    {
        $out = [];
        $ordered = ($next['marker']['kind'] ?? '') === 'ordered';
        $ordinal = $next['marker']['start'] ?? 1;
        $removed = false;
        foreach (self::align($old['children'] ?? [], $next['children'] ?? []) as $step) {
            $item = $this->listItemStep($step, $old, $next);
            $removed = $removed || !isset($step['next']);
            $out[] = $ordered && $removed && isset($step['next']) ? $this->markup->liveOrdinal($item, $ordinal) : $item;
            $ordinal += isset($step['next']) ? 1 : 0;
        }
        $first = strpos($html, '<li');
        $end = strrpos($html, '</li>');
        if ($first === false || $end === false) {
            return $html;
        }
        $head = strrpos(substr($html, 0, $first), "\n");
        $head = $head === false ? $first : $head + 1;

        return substr($html, 0, $head) . implode("\n", array_map(fn (string $item): string => $this->markup->indent($item, 1), $out))
            . substr($html, $end + 5);
    }

    /**
     * Render one structural list item while keeping its li element.
     *
     * @phpstan-param Step $step
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     *
     * @param array<mixed> $step
     * @param array<mixed> $old
     * @param array<mixed> $next
     */
    private function listItemStep(array $step, array $old, array $next): string
    {
        $kind = $step['kind'];
        $before = isset($step['old']) ? $this->itemHtml($old, $step['old'], true) : '';
        $after = isset($step['next']) ? $this->itemHtml($next, $step['next'], false) : '';
        if ($kind === 'old' || $kind === 'new') {
            $target = $kind === 'old' ? $before : $after;

            return (new DiffWholeItem($this->markup))->mark(
                $kind,
                $kind === 'old' ? $this->blocksOf($step['old'], $this->oldDefinitions)
                    : $this->blocksOf($step['next'], $this->nextDefinitions),
                $target,
                $this->fragment(...),
            );
        }
        $live = $step['kind'] === 'same' || $this->isProfiled() ? $this->itemHtml($old, $step['old'], false, true) : null;
        if ($live !== null && $this->markup->inert($live) === $this->markup->inert($after)) {
            return $after;
        }

        return $this->pairedListItem($step, $after);
    }

    /**
     * The blocks of an item or description, without those before its lead that write nothing.
     *
     * @phpstan-param DiffNode|null $node
     *
     * @param array<string, Json>|null $node
     * @param \MarkupCarve\Carve\Html\DiffDefinitions $file The definitions of the file it stands in.
     *
     * @return list<DiffNode>
     */
    private function blocksOf(?array $node, DiffDefinitions $file): array
    {
        $blocks = $file->inPlace($node['children'] ?? []);
        foreach ($blocks as $at => $block) {
            if ($this->writes($block)) {
                return array_slice($blocks, $at);
            }
        }

        return $blocks;
    }

    /**
     * Whether the render writes something at the place of a block.
     *
     * @phpstan-param DiffNode $block
     *
     * @param array<string, Json> $block
     */
    private function writes(array $block): bool
    {
        $types = array_column($block['children'] ?? [], 'type');
        $children = array_map(static fn (string $type): Node => new Node($type), $types);

        return HtmlRenderer::visible(new Node($block['type'], $children));
    }

    /**
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param string $after
     */
    private function pairedListItem(array $step, string $after): string
    {
        $left = $this->blocksOf($step['old'] ?? null, $this->oldDefinitions);
        $right = $this->blocksOf($step['next'] ?? null, $this->nextDefinitions);
        $task = isset($step['next']['task']);
        $text = $this->loneText($left, $right);

        return $text === null ? $this->nestedItem($left, $right, $after, $task)
            : $this->markup->replaceItemText($after, $text, $task);
    }

    /**
     * C2-H-220: a paired item with more than one block aligns its blocks, in the after item's `li`.
     *
     * @param list<DiffNode> $a
     * @param list<DiffNode> $b
     * @param string $after
     * @param bool $task
     */
    private function nestedItem(array $a, array $b, string $after, bool $task): string
    {
        if (!preg_match('/^<(li|dd)\b[^>]*>/', $after, $open)) {
            return $after;
        }
        $lead = substr($after, strlen($open[0]));
        $control = $task && preg_match('/^<input\b[^>]*>/', $lead, $input) ? $input[0] : '';
        $lead = ltrim(substr($lead, strlen($control)), ' ');
        $steps = self::align($a, $b);
        $onLine = (new DiffWholeItem($this->markup))->leads($b[0] ?? null) && $lead !== '' && !str_starts_with($lead, "\n");
        [$first, $rest] = $onLine ? $this->liftedLead($steps, $b[0], preg_match('/^<p[\s>]/', $lead) === 1)
            : ['', $this->itemBlocks($steps)];
        if ($control !== '') {
            if ($first !== '' || !preg_match('/^<p[\s>]/', $rest)) {
                $first = $control . ' ' . $first;
            } elseif (preg_match('/^<p\b[^>]*>/', $rest, $tag)) {
                $rest = $tag[0] . $control . ' ' . substr($rest, strlen($tag[0]));
            }
        }

        return $open[0] . $first . ($rest === '' ? '' : "\n" . $this->markup->indent($rest, 1) . "\n")
            . '</' . $open[1] . '>';
    }

    /**
     * @phpstan-param list<Step> $steps
     * @phpstan-param DiffNode $head
     *
     * @param array<mixed> $steps
     * @param array<mixed> $head
     * @param bool $element
     *
     * @return array{string, string}
     */
    private function liftedLead(array $steps, array $head, bool $element): array
    {
        foreach ($steps as $index => $step) {
            if (($step['next'] ?? null) !== $head) {
                continue;
            }
            if ((new DiffWholeItem($this->markup))->leads($step['old'] ?? null)) {
                $html = $this->blockStep($step, true);
                if (preg_match('~^(<p\b[^>]*>)(.*?)</p>~s', $html, $parts)) {
                    return [$element ? $parts[1] . $parts[2] . '</p>' : $parts[2], $this->itemBlocks($steps, $index)];
                }
            }
            $html = $this->fragment($head, inner: true);
            if (!preg_match('~^(<p\b[^>]*>)(.*?)</p>~s', $html, $parts)) {
                break;
            }
            $old = isset($step['old']) ? $this->markup->mark('old', $this->fragment($step['old'], true, inner: true), true) : '';
            $first = $this->markup->mark('new', $parts[2]);

            return [$element ? $parts[1] . $first . '</p>' : $first, $this->itemBlocks($steps, $index, $old)];
        }

        return ['', $this->itemBlocks($steps)];
    }

    /**
     * @phpstan-param list<Step> $steps
     *
     * @param array<mixed> $steps
     * @param int|null $skip
     * @param string $kept
     */
    private function itemBlocks(array $steps, ?int $skip = null, string $kept = ''): string
    {
        $out = [];
        foreach ($steps as $index => $step) {
            $html = $index === $skip ? $kept : $this->blockStep($step, true);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    /**
     * rowHtml diff rendering step.
     *
     * @phpstan-param DiffNode $table
     *
     * @param array<mixed> $table
     * @param string $type
     * @param bool $deleted
     * @param bool $oldLive
     *
     * @return list<string>
     */
    private function tableRows(array $table, string $type, bool $deleted, bool $oldLive = false): array
    {
        $html = $this->fragment($table, $deleted, $oldLive);
        $tag = match ($type) {
            'table_head' => 'thead', 'table_foot' => 'tfoot', default => 'tbody',
        };
        $sectionStart = strpos($html, '<' . $tag);
        if ($sectionStart === false) {
            return [];
        }
        $openingEnd = strpos($html, '>', $sectionStart);
        $sectionEnd = $openingEnd === false ? false : strpos($html, '</' . $tag . '>', $openingEnd);
        if ($openingEnd === false || $sectionEnd === false) {
            return [];
        }
        $rows = [];
        $at = $openingEnd + 1;
        while (($start = strpos($html, '<tr', $at)) !== false && $start < $sectionEnd) {
            $end = strpos($html, '</tr>', $start);
            if ($end === false || $end > $sectionEnd) {
                break;
            }
            $rows[] = substr($html, $start, $end + 5 - $start);
            $at = $end + 5;
        }

        return $rows;
    }

    /**
     * tableDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function tableDiff(array $old, array $next, string $html): string
    {
        foreach (['table_head' => 'thead', 'table_body' => 'tbody', 'table_foot' => 'tfoot'] as $type => $tag) {
            $a = $this->group($old, $type);
            $b = $this->group($next, $type);
            if ($a === null && $b === null) {
                continue;
            }
            $rows = $this->alignedTableRows($old, $next, $a, $b, $type);
            $replacement = '<' . $tag . ">\n" . implode("\n", array_map(
                fn (string $row): string => $this->markup->indent($row, 2),
                $rows,
            )) . "\n  </" . $tag . '>';
            $html = $b !== null ? $this->markup->replaceFirst('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s', $html, $replacement)
                : $this->insertTableGroup($html, $type, $replacement);
        }

        return $html;
    }

    /**
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode|null $a
     * @phpstan-param DiffNode|null $b
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param array<mixed>|null $a
     * @param array<mixed>|null $b
     * @param string $type
     *
     * @return list<string>
     */
    private function alignedTableRows(array $old, array $next, ?array $a, ?array $b, string $type): array
    {
        $oldRows = $a === null ? [] : $this->tableRows($old, $type, true);
        $liveOldRows = $a === null ? [] : $this->tableRows($old, $type, false, true);
        $nextRows = $b === null ? [] : $this->tableRows($next, $type, false);
        $rows = [];
        $oldIndex = 0;
        $nextIndex = 0;
        foreach (self::align($a['children'] ?? [], $b['children'] ?? []) as $step) {
            if (($step['old']['type'] ?? null) !== 'table_row' && ($step['next']['type'] ?? null) !== 'table_row') {
                continue;
            }
            $rows[] = $this->rowStep($step, $oldRows, $liveOldRows, $nextRows, $oldIndex, $nextIndex);
            $oldIndex += ($step['old']['type'] ?? null) === 'table_row' ? 1 : 0;
            $nextIndex += ($step['next']['type'] ?? null) === 'table_row' ? 1 : 0;
        }

        return $rows;
    }

    private function insertTableGroup(string $html, string $type, string $replacement): string
    {
        $anchor = $type === 'table_head' ? '~<(?:tbody|tfoot)\b~' : ($type === 'table_body' ? '~<tfoot\b~' : '~</table>~');
        $at = preg_match($anchor, $html, $found, PREG_OFFSET_CAPTURE) ? $found[0][1] : strpos($html, '</table>');
        if ($at === false) {
            return $html;
        }
        $line = strrpos(substr($html, 0, $at), "\n");
        $line = $line === false ? 0 : $line + 1;
        if (trim(substr($html, $line, $at - $line)) === '') {
            $at = $line;
        }

        return substr($html, 0, $at) . '  ' . $replacement . "\n" . substr($html, $at);
    }

    /**
     * group diff rendering step.
     *
     * @phpstan-param DiffNode $table
     *
     * @phpstan-return DiffNode|null
     *
     * @param array<mixed> $table
     * @param string $type
     *
     * @return array<mixed>|null
     */
    private function group(array $table, string $type): ?array
    {
        foreach ($table['children'] ?? [] as $child) {
            if ($child['type'] === $type) {
                return $child;
            }
        }

        return null;
    }

    /**
     * rowStep diff rendering step.
     *
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param list<string> $oldRows
     * @param list<string> $liveOldRows
     * @param list<string> $nextRows
     * @param int $oldIndex
     * @param int $nextIndex
     */
    private function rowStep(array $step, array $oldRows, array $liveOldRows, array $nextRows, int $oldIndex, int $nextIndex): string
    {
        $before = ($step['old']['type'] ?? null) === 'table_row' ? ($oldRows[$oldIndex] ?? '') : '';
        $after = ($step['next']['type'] ?? null) === 'table_row' ? ($nextRows[$nextIndex] ?? '') : '';
        if (
            $step['kind'] === 'same' && ($this->markup->inert($before) === $this->markup->inert($after)
            || $this->markup->inert($liveOldRows[$oldIndex] ?? '') === $this->markup->inert($after))
        ) {
            return $after;
        }
        if (isset($step['old'], $step['next'])) {
            return $this->pairedRow($step['old'], $step['next'], $before, $after);
        }
        $kind = $step['kind'];
        $target = $kind === 'old' ? $before : $after;

        return preg_replace_callback(
            '~(<t[dh]\\b[^>]*>)(.*?)(</t[dh]>)~s',
            fn (array $m): string => $m[1] . $this->markup->mark($kind, $m[2]) . $m[3],
            $target,
        ) ?? $target;
    }

    /**
     * pairedRow diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $before
     * @param string $after
     */
    private function pairedRow(array $old, array $next, string $before, string $after): string
    {
        preg_match_all('~<t[dh]\\b[^>]*>.*?</t[dh]>~s', $before, $oldTags);
        preg_match_all('~<t[dh]\\b[^>]*>.*?</t[dh]>~s', $after, $nextTags);
        $a = array_values(array_filter($old['children'] ?? [], static fn (array $cell): bool => !isset($cell['span'])));
        $b = array_values(array_filter($next['children'] ?? [], static fn (array $cell): bool => !isset($cell['span'])));
        if (count($a) !== count($oldTags[0]) || count($b) !== count($nextTags[0])) {
            return $after;
        }
        $parts = [];
        $oi = $ni = 0;
        foreach (self::align($a, $b) as $step) {
            $left = isset($step['old']) ? $oldTags[0][$oi++] : '';
            $right = isset($step['next']) ? $nextTags[0][$ni++] : '';
            $parts[] = $this->cellStep($step, $left, $right);
        }
        $start = strpos($after, '<td');
        if ($start === false) {
            $start = strpos($after, '<th');
        }
        $lastTag = end($nextTags[0]);
        $end = $lastTag === false ? false : strrpos($after, $lastTag);

        return $start === false || $end === false ? $after
            : substr($after, 0, $start) . implode('', $parts) . substr($after, $end + strlen($lastTag));
    }

    /**
     * Mark a table cell's content while retaining its required cell element.
     *
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param string $left
     * @param string $right
     */
    private function cellStep(array $step, string $left, string $right): string
    {
        if ($step['kind'] === 'old' || $step['kind'] === 'new') {
            $target = $step['kind'] === 'old' ? $left : $right;

            return $this->markup->withInside($target, $this->markup->mark($step['kind'], $this->markup->inside($target)));
        }
        if ($step['kind'] === 'same' && $this->markup->inert($left) === $this->markup->inert($right)) {
            return $right;
        }
        $oldText = (new DiffWholeItem($this->markup))->cellText($step['old']);
        $newText = (new DiffWholeItem($this->markup))->cellText($step['next']);

        if ($oldText !== null && $newText !== null) {
            return $this->markup->withInside($right, $this->inlineSteps($oldText, $newText));
        }
        [$old, $new] = [$this->markup->inside($left), $this->markup->inside($right)];

        return $this->markup->inert($old) === $this->markup->inert($new) ? $right
            : $this->markup->withInside($right, $this->markup->mark('old', $old) . $this->markup->mark('new', $new));
    }

    /**
     * definitionDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function definitionDiff(array $old, array $next, string $html): string
    {
        $items = [];
        foreach (self::align($old['children'] ?? [], $next['children'] ?? []) as $step) {
            $items[] = $this->definitionStep($step, $old, $next);
        }

        return $this->markup->withInside($html, "\n  " . implode("\n  ", $items) . "\n");
    }

    /**
     * definitionStep diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param array<mixed> $old
     * @param array<mixed> $next
     */
    private function definitionStep(array $step, array $old, array $next): string
    {
        $a = $step['old'] ?? null;
        $b = $step['next'] ?? null;
        $before = $a === null ? '' : $this->definitionElement($old, $a, true);
        $after = $b === null ? '' : $this->definitionElement($next, $b, false);
        if ($step['kind'] === 'old' || $step['kind'] === 'new') {
            $target = $step['kind'] === 'old' ? $before : $after;

            if ($a !== null && $a['type'] === 'definition_term' || $b !== null && $b['type'] === 'definition_term') {
                return $this->markup->withInside($target, $this->markup->mark($step['kind'], $this->markup->inside($target)));
            }

            return $this->descriptionLayout((new DiffWholeItem($this->markup))->mark(
                $step['kind'],
                $step['kind'] === 'old' ? $this->blocksOf($a, $this->oldDefinitions) : $this->blocksOf($b, $this->nextDefinitions),
                $target,
                $this->fragment(...),
            ));
        }
        if ($step['kind'] === 'same' && $this->markup->inert($before) === $this->markup->inert($after)) {
            return $after;
        }
        if (
            $this->isProfiled()
            && $this->markup->inert($this->definitionElement($old, $a, false, true)) === $this->markup->inert($after)
        ) {
            return $after;
        }

        return $this->pairedDefinition($a, $b, $before, $after);
    }

    /**
     * Compare the text slot of corresponding definition elements.
     *
     * @phpstan-param DiffNode $a
     * @phpstan-param DiffNode $b
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @param string $before
     * @param string $after
     */
    private function pairedDefinition(array $a, array $b, string $before, string $after): string
    {
        if ($b['type'] === 'definition_description') {
            $left = $this->blocksOf($a, $this->oldDefinitions);
            $right = $this->blocksOf($b, $this->nextDefinitions);
            // C2-H-221: the text of a lone paragraph stands in the description itself, and so do its marks.
            $text = preg_match('/<p[\s>]/', $after) ? null : $this->loneText($left, $right);
            if ($text !== null) {
                return $this->markup->withInside($after, $text);
            }

            return $this->descriptionLayout($this->nestedItem($left, $right, $after, false));
        }
        $left = $a['type'] === 'definition_term' ? ($a['children'] ?? []) : ($a['children'][0]['children'] ?? null);
        $right = $b['type'] === 'definition_term' ? ($b['children'] ?? []) : ($b['children'][0]['children'] ?? null);

        return $left !== null && $right !== null && !str_contains($after, '<p')
            ? $this->markup->withInside($after, $this->inlineSteps($left, $right))
            : $this->markup->pairInside($before, $after);
    }

    /**
     * The marked text of two containers that hold one paragraph each, or null where those are compared as blocks: a
     * caption stands outside the text, and so do changed attributes, which no mark in the text would show.
     *
     * @param list<DiffNode> $a
     * @param list<DiffNode> $b
     */
    private function loneText(array $a, array $b): ?string
    {
        $paragraph = NodeType::Paragraph->value;
        if (count($a) !== 1 || count($b) !== 1 || $a[0]['type'] !== $paragraph || $b[0]['type'] !== $paragraph) {
            return null;
        }
        [$old, $next] = [$a[0], $b[0]];
        if (isset($old['caption']) || isset($next['caption'])) {
            return null;
        }
        // An image or equation alone writes no element that would hold the attributes.
        if ((new DiffWholeItem($this->markup))->losesAttributes($old + $next)) {
            return null;
        }
        $steps = fn (): string => $this->inlineSteps($old['children'] ?? [], $next['children'] ?? []);
        $text = $this->inFiles($old, $next, $steps);
        $slot = ['children' => true];

        return $this->markup->hasMarks($text) || self::equal(array_diff_key($old, $slot), array_diff_key($next, $slot))
            ? $text : null;
    }

    private function descriptionLayout(string $html): string
    {
        $indented = $this->markup->indent($html, 1);

        return str_starts_with($indented, '  ') ? substr($indented, 2) : $indented;
    }

    /**
     * definitionElement diff rendering step.
     *
     * @phpstan-param DiffNode $child
     * @phpstan-param DiffNode $list
     *
     * @param array<mixed> $list
     * @param array<mixed> $child
     * @param bool $deleted
     * @param bool $oldLive
     */
    private function definitionElement(array $list, array $child, bool $deleted, bool $oldLive = false): string
    {
        $list['children'] = [$child];
        $html = $this->fragment($list, $deleted, $oldLive);
        $tag = $child['type'] === 'definition_term' ? 'dt' : 'dd';

        return preg_match('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s', $html, $match) ? $match[0] : '';
    }
}
