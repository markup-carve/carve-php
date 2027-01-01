<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;

/**
 * C2-H-220: the paired quotes, lists, tables and description lists of a diff. Their required `li`, `tr`, `td`, `dt`
 * and `dd` elements stay in place and the markers go inside their content.
 *
 * @phpstan-type RowGroup \MarkupCarve\Carve\Ast\Node\TableHead|\MarkupCarve\Carve\Ast\Node\TableBody|\MarkupCarve\Carve\Ast\Node\TableFoot
 *
 * @internal
 */
final readonly class DiffStructures
{
    /**
     * The row groups of a table and their elements, in document order.
     *
     * @var array<class-string<RowGroup>, string>
     */
    private const GROUPS = [TableHead::class => 'thead', TableBody::class => 'tbody', TableFoot::class => 'tfoot'];

    /**
     * Where a row group missing from the after table goes: before this tag.
     *
     * @var array<class-string<RowGroup>, string>
     */
    private const GROUP_ANCHORS = [
        TableHead::class => '~<(?:tbody|tfoot)\b~',
        TableBody::class => '~<tfoot\b~',
        TableFoot::class => '~</table>~',
    ];

    /**
     * @var string
     */
    private const CELL = '~<t[dh]\\b[^>]*>.*?</t[dh]>~s';

    /**
     * @var string
     */
    private const LEAD_PARAGRAPH = '~^(<p\\b[^>]*>)(.*?)</p>(?:\\n|$)~s';

    /**
     * @param \MarkupCarve\Carve\Html\Typed\Diff\TypedDiffRenderer $diff
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup $markup
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffAlignment<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \Closure(\MarkupCarve\Carve\Ast\BlockContent): bool $visible Whether the render writes a block.
     */
    public function __construct(
        private TypedDiffRenderer $diff,
        private DiffMarkup $markup,
        private DiffAlignment $nodes,
        private Closure $visible,
    ) {
    }

    public function quote(BlockQuote $old, BlockQuote $next, string $html): string
    {
        $a = $old->children;
        $b = $next->children;
        $text = preg_match('/^<blockquote\b[^>]*><p\b/', $html) === 1 ? $this->diff->loneText($a, $b) : null;
        if ($text !== null) {
            return $this->markup->replaceText($html, $text);
        }
        $start = strpos($html, '<blockquote');
        $open = $start === false ? false : strpos($html, '>', $start);
        $close = strrpos($html, '</blockquote>');
        if ($start === false || $open === false || $close === false) {
            return $html;
        }
        $body = $this->diff->blockSteps($a, $b, true);
        preg_match('/(?:^|\n)( *)$/', substr($html, 0, $start), $indent);
        $level = intdiv(strlen($indent[1] ?? ''), 2);
        $inner = $body === '' ? "\n" : "\n" . $this->markup->indent($body, $level + 1) . "\n" . str_repeat('  ', $level);

        return substr($html, 0, $open + 1) . $inner . substr($html, $close);
    }

    public function list(ListNode $old, ListNode $next, string $html): string
    {
        $out = [];
        $ordinal = $next->marker instanceof ListNodeMarkerOrdered ? ($next->marker->start ?? 1) : null;
        $removed = false;
        foreach ($this->nodes->align($old->children, $next->children) as $step) {
            $item = $this->listItemStep($step, $old, $next);
            $removed = $removed || $step->kind === DiffStepKind::Old;
            if ($ordinal !== null && $step->next !== null) {
                $item = $removed ? $this->liveOrdinal($item, $ordinal) : $item;
                $ordinal++;
            }
            $out[] = $item;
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

    public function table(Table $old, Table $next, string $html): string
    {
        foreach (self::GROUPS as $class => $tag) {
            $a = $this->group($old, $class);
            $b = $this->group($next, $class);
            if ($a === null && $b === null) {
                continue;
            }
            $rows = [];
            foreach ($this->nodes->align($a->children ?? [], $b->children ?? []) as $step) {
                $rows[] = $this->rowStep($step, $old, $next, $a, $b);
            }
            $replacement = '<' . $tag . ">\n" . implode("\n", array_map(
                fn (string $row): string => $this->markup->indent($row, 2),
                $rows,
            )) . "\n  </" . $tag . '>';
            $html = $b !== null ? (preg_replace_callback(
                '~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s',
                static fn (): string => $replacement,
                $html,
                1,
            ) ?? $html)
                : $this->insertTableGroup($html, self::GROUP_ANCHORS[$class], $replacement);
        }

        return $html;
    }

    public function definitions(DefinitionList $old, DefinitionList $next, string $html): string
    {
        $items = [];
        foreach ($this->nodes->align($old->children, $next->children) as $step) {
            $items[] = $this->definitionStep($step, $old, $next);
        }

        return $this->markup->withInside(
            $html,
            "\n" . implode("\n", array_map(fn (string $item): string => $this->markup->indent($item, 1), $items)) . "\n",
        );
    }

    /**
     * C2-H-219: a deleted `<li>` still takes a number, so a later live item states its after-list ordinal.
     */
    private function liveOrdinal(string $item, int $ordinal): string
    {
        return preg_replace('/^<li\b(?![^>]*\svalue=)/', '<li value="' . $ordinal . '"', $item, 1) ?? $item;
    }

    private function itemHtml(ListNode $list, Node $item, bool $deleted, bool $oldLive = false): string
    {
        $html = $this->diff->fragment($list->withChildren([$item]), $deleted, $oldLive);
        $start = strpos($html, '<li');
        $end = strrpos($html, '</li>');

        // The item is kept relative to its own `<li>` column; list() places it.
        return $start === false || $end === false ? '' : $this->markup->indent(substr($html, $start, $end + 5 - $start), -1);
    }

    /**
     * One list item, its `li` element kept.
     */
    private function listItemStep(DiffStep $step, ListNode $old, ListNode $next): string
    {
        $before = $step->old instanceof Node ? $this->itemHtml($old, $step->old, true) : '';
        $after = $step->next instanceof Node ? $this->itemHtml($next, $step->next, false) : '';
        if ($step->kind === DiffStepKind::Old || $step->kind === DiffStepKind::New) {
            return $this->whole($step, $before, $after);
        }
        $item = $this->diff->node($step->old);
        if (
            $step->kind === DiffStepKind::Same
            && $this->markup->inert($this->itemHtml($old, $item, false, true)) === $this->markup->inert($after)
        ) {
            return $after;
        }
        if ($this->diff->writesSame(fn (): string => $this->itemHtml($old, $item, false, true), $before, $after)) {
            return $after;
        }
        $left = $this->blocksOf($item);
        $nextItem = $this->diff->node($step->next);
        $right = $this->blocksOf($nextItem);
        $task = $nextItem instanceof ListItem && $nextItem->task !== null;
        $text = $this->diff->loneText($left, $right);

        return $text === null ? $this->nestedBlocks($left, $right, $task, $after)
            : $this->markup->replaceItemText($after, $text, $task);
    }

    /**
     * The blocks of an item or description from the first that writes something, which render lays out as the lead.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function blocksOf(Node $node): array
    {
        $blocks = $this->diff->children($node) ?? [];
        while ($blocks !== [] && $blocks[0] instanceof BlockContent && !($this->visible)($blocks[0])) {
            array_shift($blocks);
        }

        return $blocks;
    }

    /**
     * C2-H-133: an unexpanded include without a caption is laid out as a paragraph.
     */
    private function leads(Node|string|null $node): bool
    {
        return $node instanceof Paragraph || ($node instanceof IncludeNode && $node->caption === null);
    }

    /**
     * A whole inserted or deleted item, term or description, its element kept.
     */
    private function whole(DiffStep $step, string $before, string $after): string
    {
        $old = $step->kind === DiffStepKind::Old;
        $node = $this->diff->node($old ? $step->old : $step->next);
        $html = $old ? $before : $after;

        return $node instanceof DefinitionTerm
            ? $this->markup->markInside($step->kind, $html)
            : $this->markedBlocks($step->kind, $this->blocksOf($node), $html);
    }

    /**
     * A whole item or description marked block by block in render's layout (carve#7966): the checkbox and tight lead
     * inline on the opening line, each other block in its own block marker one step in.
     *
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffStepKind $kind
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     * @param string $html
     */
    private function markedBlocks(DiffStepKind $kind, array $children, string $html): string
    {
        if (!preg_match('/^<(li|dd)\b[^>]*>/', $html, $open)) {
            return $this->markup->markInside($kind, $html);
        }
        $control = preg_match('/^<input\b[^>]*>/', substr($html, strlen($open[0])), $input) ? $input[0] : '';
        $lead = substr($html, strlen($open[0]) + strlen($control));
        $lead = str_starts_with($lead, ' ') ? substr($lead, 1) : $lead;
        $checkbox = $control === '' ? '' : $control . ' ';
        $deleted = $kind === DiffStepKind::Old;
        $head = $children[0] ?? null;
        $found = $this->leads($head) && $lead !== '' && !str_starts_with($lead, "\n")
            && preg_match(self::LEAD_PARAGRAPH, $this->leadHtml($children, $lead, $open[1], $deleted), $paragraph);
        $first = $this->markup->mark($kind, $checkbox);
        if ($found) {
            $first = preg_match('/^<p[\s>]/', $lead)
                ? $first . $paragraph[1] . $this->markup->mark($kind, $paragraph[2]) . '</p>'
                : $this->markup->mark($kind, $checkbox . $paragraph[2]);
        }
        $rest = [];
        foreach (array_slice($children, $found ? 1 : 0) as $child) {
            $block = $this->markup->mark($kind, $this->diff->fragment($child, $deleted, inner: true), true);
            if ($block !== '') {
                $rest[] = $block;
            }
        }
        $body = implode("\n", $rest);

        return $open[0] . $first . ($body === '' ? '' : "\n" . $this->markup->indent($body, 1) . "\n") . '</' . $open[1] . '>';
    }

    /**
     * The lead paragraph as `<p>` HTML. An element whose only block is that paragraph already holds it, so it is not
     * rendered again.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     * @param string $lead
     * @param string $tag
     * @param bool $deleted
     */
    private function leadHtml(array $children, string $lead, string $tag, bool $deleted): string
    {
        if (count($children) === 1 && str_ends_with($lead, '</' . $tag . '>')) {
            $text = substr($lead, 0, -strlen($tag) - 3);

            return preg_match('/^<p[\s>]/', $text) ? $text : '<p>' . $text . '</p>';
        }

        return $this->diff->fragment($children[0], $deleted, inner: true);
    }

    /**
     * The blocks of an item or description as render lays them out: the first paragraph on the opening line when render
     * puts it there, the other blocks one step in, the closing tag on its own line.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $a
     * @param list<\MarkupCarve\Carve\Ast\Node> $b
     * @param bool $task
     * @param string $html
     */
    private function nestedBlocks(array $a, array $b, bool $task, string $html): string
    {
        if (!preg_match('/^<(li|dd)\b[^>]*>/', $html, $open)) {
            return $html;
        }
        $control = $task && preg_match('/^<input\b[^>]*>/', substr($html, strlen($open[0])), $input) ? $input[0] : null;
        $lead = substr($html, strlen($open[0]) + strlen($control ?? ''));
        $lead = str_starts_with($lead, ' ') ? substr($lead, 1) : $lead;
        $onLine = $this->leads($b[0] ?? null) && $lead !== '' && !str_starts_with($lead, "\n");
        [$first, $rest] = $onLine ? $this->liftedLead($a, $b, preg_match('/^<p[\s>]/', $lead) === 1)
            : ['', $this->diff->blockSteps($a, $b, true)];
        if ($control !== null) {
            if ($first !== '' || !preg_match('/^<p[\s>]/', $rest)) {
                $first = $control . ' ' . $first;
            } elseif (preg_match('/^<p\b[^>]*>/', $rest, $tag)) {
                $rest = $tag[0] . $control . ' ' . substr($rest, strlen($tag[0]));
            }
        }

        return $open[0] . $first . ($rest === '' ? '' : "\n" . $this->markup->indent($rest, 1) . "\n") . '</' . $open[1] . '>';
    }

    /**
     * Lifts the first paragraph of `$b` onto the opening line, as text or (`$element`) as its `<p>`, whatever steps come
     * before it. A lead with no old paragraph (inserted, or paired with another block) is marked inline; that old block
     * stays a deleted block (carve#7965).
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $a
     * @param list<\MarkupCarve\Carve\Ast\Node> $b
     * @param bool $element
     *
     * @return array{0: string, 1: string} The opening-line text and the remaining blocks.
     */
    private function liftedLead(array $a, array $b, bool $element): array
    {
        $steps = $this->nodes->align($a, $b);
        $lead = null;
        foreach ($steps as $step) {
            if ($step->next === $b[0]) {
                $lead = $step;

                break;
            }
        }
        if ($lead === null) {
            return ['', $this->blocks($steps)];
        }
        if ($this->leads($lead->old)) {
            if (!preg_match(self::LEAD_PARAGRAPH, $this->diff->blockStep($lead, true), $found)) {
                return ['', $this->blocks($steps)];
            }

            return [$element ? $found[1] . $found[2] . '</p>' : $found[2], $this->blocks($steps, $lead)];
        }
        if (!preg_match(self::LEAD_PARAGRAPH, $this->diff->fragment($b[0], inner: true), $found)) {
            return ['', $this->blocks($steps)];
        }
        $kept = $lead->old instanceof Node
            ? $this->markup->mark(DiffStepKind::Old, $this->diff->fragment($lead->old, true, inner: true), true) : '';
        $text = $this->markup->mark(DiffStepKind::New, $found[2]);

        return [$element ? $found[1] . $text . '</p>' : $text, $this->blocks($steps, $lead, $kept)];
    }

    /**
     * The aligned blocks of an item, one per line; `$skip` is written as `$kept`.
     *
     * @param list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep> $steps
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffStep|null $skip
     * @param string $kept
     */
    private function blocks(array $steps, ?DiffStep $skip = null, string $kept = ''): string
    {
        $out = [];
        foreach ($steps as $step) {
            $html = $step === $skip ? $kept : $this->diff->blockStep($step, true);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param class-string<RowGroup> $class
     */
    private function group(Table $table, string $class): TableHead|TableBody|TableFoot|null
    {
        foreach ($table->children as $child) {
            if ($child instanceof $class) {
                return $child;
            }
        }

        return null;
    }

    /**
     * The `tr` of `$row` alone in `$group`, with every group of that kind in the table replaced by it.
     */
    private function rowHtml(
        Table $table,
        TableHead|TableBody|TableFoot $group,
        Node $row,
        bool $deleted,
        bool $oldLive = false,
    ): string {
        $only = $group->withChildren([$row]);
        $children = [];
        foreach ($table->children as $part) {
            $children[] = $part::class === $group::class ? $only : $part;
        }
        $html = $this->diff->fragment($table->withChildren($children), $deleted, $oldLive);
        $section = strpos($html, '<' . self::GROUPS[$group::class]);
        $start = $section === false ? false : strpos($html, '<tr', $section);
        $end = $start === false ? false : strpos($html, '</tr>', $start);

        return $start === false || $end === false ? '' : substr($html, $start, $end + 5 - $start);
    }

    private function rowStep(
        DiffStep $step,
        Table $old,
        Table $next,
        TableHead|TableBody|TableFoot|null $a,
        TableHead|TableBody|TableFoot|null $b,
    ): string {
        $before = $a !== null && $step->old instanceof Node ? $this->rowHtml($old, $a, $step->old, true) : '';
        $after = $b !== null && $step->next instanceof Node ? $this->rowHtml($next, $b, $step->next, false) : '';
        // An equal row whose links now resolve elsewhere (a changed definition) is paired like any other row.
        if (
            $step->kind === DiffStepKind::Same && $a !== null && $step->old instanceof Node
            && ($this->markup->inert($before) === $this->markup->inert($after)
                || $this->markup->inert($this->rowHtml($old, $a, $step->old, false, true)) === $this->markup->inert($after))
        ) {
            return $after;
        }
        if ($step->kind === DiffStepKind::Same || $step->kind === DiffStepKind::Pair) {
            return $this->pairedRow($this->diff->node($step->old), $this->diff->node($step->next), $before, $after);
        }
        $kind = $step->kind;
        $target = $kind === DiffStepKind::Old ? $before : $after;
        $markup = $this->markup;

        return $markup->replaceMatches(
            self::CELL,
            $target,
            static fn (string $cell): string => $markup->markInside($kind, $cell),
        );
    }

    private function pairedRow(Node $old, Node $next, string $before, string $after): string
    {
        preg_match_all(self::CELL, $before, $oldTags);
        preg_match_all(self::CELL, $after, $nextTags);
        $a = $this->cells($old);
        $b = $this->cells($next);
        if (count($a) !== count($oldTags[0]) || count($b) !== count($nextTags[0])) {
            return $after;
        }
        $parts = [];
        $oi = 0;
        $ni = 0;
        foreach ($this->nodes->align($a, $b) as $step) {
            $left = $step->old !== null ? $oldTags[0][$oi++] : '';
            $right = $step->next !== null ? $nextTags[0][$ni++] : '';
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
     * The cells of a row that write an element: span placeholders write none.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function cells(Node $row): array
    {
        $out = [];
        foreach ($this->diff->children($row) ?? [] as $cell) {
            if (!$cell instanceof TableCell || $cell->span === null) {
                $out[] = $cell;
            }
        }

        return $out;
    }

    /**
     * One table cell, its element kept.
     */
    private function cellStep(DiffStep $step, string $left, string $right): string
    {
        if ($step->kind === DiffStepKind::Old || $step->kind === DiffStepKind::New) {
            return $this->markup->markInside($step->kind, $step->kind === DiffStepKind::Old ? $left : $right);
        }
        if ($step->kind === DiffStepKind::Same && $this->markup->inert($left) === $this->markup->inert($right)) {
            return $right;
        }
        [$oldCell, $newCell] = [$this->diff->node($step->old), $this->diff->node($step->next)];
        [$oldText, $newText] = [$this->cellText($oldCell), $this->cellText($newCell)];
        if ($oldText !== null && $newText !== null) {
            return $this->markup->withInside($right, $this->diff->inlineSteps($oldText, $newText));
        }
        [$old, $new] = [$this->markup->inside($left), $this->markup->inside($right)];

        return $this->markup->inert($old) === $this->markup->inert($new)
            && $this->diff->sameNodes($this->shown($oldCell), $this->shown($newCell)) ? $right
            : $this->markup->withInside($right, $this->markup->mark(DiffStepKind::Old, $old)
                . $this->markup->mark(DiffStepKind::New, $new));
    }

    /**
     * The blocks of a cell that the render writes.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function shown(Node $cell): array
    {
        return array_values(array_filter(
            $this->diff->children($cell) ?? [],
            fn (Node $block): bool => !$block instanceof BlockContent || ($this->visible)($block),
        ));
    }

    /**
     * The text of a cell that holds one paragraph of its own; null for other blocks.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function cellText(Node $node): ?array
    {
        $blocks = $node instanceof TableCell ? $node->children : [];
        $first = count($blocks) === 1 ? $blocks[0] : null;

        return $first instanceof Paragraph || $first instanceof CellParagraph ? $this->diff->children($first) : null;
    }

    /**
     * The marked text of two terms, or of two descriptions of one paragraph; null for other blocks.
     */
    private function definitionText(Node $a, Node $b): ?string
    {
        if ($a instanceof DefinitionTerm && $b instanceof DefinitionTerm) {
            return $this->diff->inlineSteps($a->children, $b->children);
        }

        return $a instanceof DefinitionDescription && $b instanceof DefinitionDescription
            ? $this->diff->loneText($a->children, $b->children) : null;
    }

    private function insertTableGroup(string $html, string $anchor, string $replacement): string
    {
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

    private function definitionStep(DiffStep $step, DefinitionList $old, DefinitionList $next): string
    {
        $a = $step->old instanceof Node ? $step->old : null;
        $b = $step->next instanceof Node ? $step->next : null;
        $before = $a === null ? '' : $this->definitionElement($old, $a, true);
        $after = $b === null ? '' : $this->definitionElement($next, $b, false);
        if ($step->kind === DiffStepKind::Old || $step->kind === DiffStepKind::New) {
            return $this->whole($step, $before, $after);
        }
        if ($step->kind === DiffStepKind::Same && $this->markup->inert($before) === $this->markup->inert($after)) {
            return $after;
        }
        if ($a === null || $b === null) {
            return $after;
        }
        if ($this->diff->writesSame(fn (): string => $this->definitionElement($old, $a, false, true), $before, $after)) {
            return $after;
        }
        $text = preg_match('/<p[\s>]/', $after) ? null : $this->definitionText($a, $b);
        if ($text !== null) {
            return $this->markup->withInside($after, $text);
        }
        if ($a instanceof DefinitionDescription && $b instanceof DefinitionDescription) {
            return $this->nestedBlocks($this->blocksOf($a), $this->blocksOf($b), false, $after);
        }

        return $this->markup->withInside($after, $this->markup->mark(DiffStepKind::Old, $this->markup->inside($before))
            . $this->markup->mark(DiffStepKind::New, $this->markup->inside($after)));
    }

    private function definitionElement(DefinitionList $list, Node $child, bool $deleted, bool $oldLive = false): string
    {
        $html = $this->diff->fragment($list->withChildren([$child]), $deleted, $oldLive);
        $tag = $child instanceof DefinitionTerm ? 'dt' : 'dd';

        return preg_match('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s', $html, $match) ? $this->markup->indent($match[0], -1) : '';
    }
}
