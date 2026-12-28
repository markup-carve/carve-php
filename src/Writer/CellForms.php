<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-067, C2-W-088, C2-W-117: the content of a pipe table cell as its source can read back: a space for a soft break and
 * for a line feed in a value, the content of a form that is not written, no blanks at the ends of a line.
 *
 * @internal
 */
final class CellForms
{
    /**
     * The fields that no source holds at a text or a hard break. Behind a code span they end it.
     *
     * @var array<string>
     */
    private const TEXT_FIELDS = ['attrs', 'lang', 'dir'];

    /**
     * What the forms leave out, by path.
     *
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $losses = [];

    /**
     * The fields that a report names in the cell being read.
     */
    private ?LostFields $lost = null;

    private readonly LossEntry $entries;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param bool $supplied False for a tree that a source reads as, where a text beside a line comment stands on another line.
     */
    public function __construct(private readonly NodeRead $read, private readonly bool $supplied = false)
    {
        $this->entries = new LossEntry();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\LostPlaces|null $lost The lost fields of a supplied table.
     * @param string $supplied The path of that table in the supplied tree.
     */
    public function table(Table $table, string $path, ?LostPlaces $lost = null, string $supplied = ''): FormTable
    {
        $rows = [];
        foreach ($this->read->childList($table) as $g => $group) {
            foreach ($this->read->childList($group) as $r => $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $at = $path . '/children/' . $g . '/children/' . $r;
                $from = $supplied . '/children/' . $g . '/children/' . $r;
                $cells = [];
                foreach ($this->read->childList($row) as $c => $cell) {
                    $content = $this->read->childList($cell)[0] ?? null;
                    $cells[$c] = $content instanceof CellParagraph ? $this->cell(
                        $this->read->childList($content),
                        $at . '/children/' . $c . '/children/0/children',
                        $lost?->in($from . '/children/' . $c),
                    ) : [];
                }
                $rows[] = new FormRow($lost?->bare($row, $from) ?? $row, $at, $cells);
            }
        }

        return new FormTable($table, $rows);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes The content of a cell.
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\LostFields|null $lost
     *
     * @return array<\MarkupCarve\Carve\Writer\CellItem>
     */
    public function cell(array $nodes, string $path, ?LostFields $lost = null): array
    {
        $this->lost = $lost;
        $items = $this->joined($this->items($nodes, $path));
        $items = $this->supplied ? $this->taken($items) : $items;
        $forms = [];
        foreach ($items as $at => $item) {
            $node = $item->node;
            if (!$node instanceof Text) {
                $forms[] = $item;

                continue;
            }
            $value = $node->value;
            if ($at === 0 || $items[$at - 1]->node instanceof HardBreak) {
                $value = ltrim($value, " \t");
                if ($value !== $node->value && ($value !== '' || isset($items[$at + 1]))) {
                    $this->loseLeadingBlanks($item);
                }
            }
            if (!isset($items[$at + 1]) || $this->endsLine($items[$at + 1]->node)) {
                $value = rtrim($value, " \t");
            }
            if ($value !== '') {
                $forms[] = $value === $node->value ? $item : new CellItem($this->read->text($value), $item->origins, $this->lost);
            }
        }

        return $forms;
    }

    /**
     * C2-B-171: the blanks at the start of a line are padding, so the first text with content loses its own.
     */
    private function loseLeadingBlanks(CellItem $item): void
    {
        foreach ($item->origins as $path => $node) {
            $value = $this->read->value($node);
            $content = ltrim($value, " \t");
            if ($content !== $value) {
                $this->lose($path . '/value', $this->entries->field($node, $path, 'value'));
            }
            if ($content !== '') {
                return;
            }
        }
    }

    /**
     * Whether the blanks in front of `$node` are no content.
     */
    private function endsLine(Node $node): bool
    {
        return $node instanceof HardBreak || ($node instanceof Comment && $node->form === CommentForm::Line);
    }

    /**
     * C2-W-059: a line comment takes in the text behind it, and ends without blanks.
     *
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $items
     *
     * @return array<\MarkupCarve\Carve\Writer\CellItem>
     */
    private function taken(array $items): array
    {
        $items = array_values($items);
        $at = count($items) - 1;
        $text = ($items[$at] ?? null)?->node instanceof Text ? $at : null;
        $at = $text === null ? $at : $at - 1;
        $comment = ($items[$at] ?? null)?->node;
        if (!$comment instanceof Comment || !$this->endsLine($comment)) {
            return $items;
        }
        $behind = $text === null ? '' : $this->read->value($items[$text]->node);
        $value = rtrim($comment->value . $behind, " \t");
        if ($value === $comment->value || ($text !== null && trim($behind, " \t") === '')) {
            return $items;
        }
        $origins = $items[$at]->origins + ($text === null ? [] : $items[$text]->origins);
        foreach ($origins as $path => $node) {
            if ($node instanceof Comment || $node instanceof Text) {
                $this->lose($path . '/value', $this->entries->field($node, $path, 'value'));
            }
        }

        return [...array_slice($items, 0, $at), new CellItem($this->read->withValue($comment, $value), $items[$at]->origins, $this->lost)];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\CellItem>
     */
    private function items(array $nodes, string $path): array
    {
        $items = [];
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            $content = $this->unwritten($node);
            if ($content === null) {
                $items[] = new CellItem($this->form($node, $here), [$here => $node], $this->lost);

                continue;
            }
            $this->lose($here, $this->entries->node($node, $here));
            array_push($items, ...$this->items($this->read->nodes($node, $content) ?? [], $here . '/' . $content));
        }

        return $items;
    }

    /**
     * The field with the content of a node that is written as its content.
     */
    private function unwritten(Node $node): ?string
    {
        if ($node instanceof SmallCaps) {
            return 'children';
        }
        if (!$node instanceof InlineExtension || $this->read->spellsExtension($node)) {
            return null;
        }

        return $node->fallback === null ? 'children' : 'fallback';
    }

    private function form(Node $node, string $path): Node
    {
        if ($node instanceof SoftBreak) {
            $this->lose($path, $this->entries->node($node, $path));

            return $this->read->text(' ');
        }
        if ($node instanceof Text) {
            return $this->text($node, $path);
        }
        if ($node instanceof HardBreak) {
            return $this->hardBreak($node, $path);
        }
        $node = $this->undirected($node, $path);
        if (
            $node instanceof Code || $node instanceof Math || $node instanceof LiteralInline || $node instanceof RawInline
            || $node instanceof Comment
        ) {
            $value = $this->line($node, $node->value, $path);

            return $value === $node->value ? $node : $this->read->withValue($node, $value);
        }

        return $this->wrapper($node, $path);
    }

    /**
     * `$node` without a direction, which no source holds. An atom with an earlier lost field has the report of that one.
     */
    private function undirected(Node $node, string $path): Node
    {
        if (!$this->read->has($node, 'dir')) {
            return $node;
        }
        if (!isset(Inline::NO_HOSTS[$node->type()->value]) || !$this->read->hasAny($node, ['attrs', 'lang'])) {
            $this->lose($path . '/dir', $this->entries->field($node, $path, 'dir'));
        }

        return $this->read->without($node, 'dir');
    }

    private function hardBreak(HardBreak $break, string $path): HardBreak
    {
        return $this->withoutFields($break, $path) ? $this->read->without($break, ...self::TEXT_FIELDS) : $break;
    }

    /**
     * Whether `$node` has one of the fields that its source cannot hold; each is reported.
     */
    private function withoutFields(Node $node, string $path): bool
    {
        $lost = false;
        foreach (self::TEXT_FIELDS as $field) {
            if ($this->read->has($node, $field)) {
                $this->lose($path . '/' . $field, $this->entries->field($node, $path, $field));
                $lost = true;
            }
        }

        return $lost;
    }

    private function text(Text $text, string $path): Text
    {
        $value = $this->line($text, str_replace("\0", "\u{FFFD}", $text->value), $path);

        return $this->withoutFields($text, $path) || $value !== $text->value ? $this->read->text($value) : $text;
    }

    private function line(Node $node, string $value, string $path): string
    {
        if (!str_contains($value, "\n")) {
            return $value;
        }
        $this->lose($path . '/value', $this->entries->field($node, $path, 'value'));

        return str_replace("\n", ' ', $value);
    }

    private function wrapper(Node $node, string $path): Node
    {
        $changes = [];
        foreach (['children', 'pairs', 'base', 'annotation'] as $field) {
            $nodes = $this->read->nodes($node, $field) ?? [];
            $forms = array_map(
                static fn (CellItem $item): Node => $item->node,
                $this->joined($this->items($nodes, $path . '/' . $field)),
            );
            if ($forms !== array_values($nodes)) {
                $changes[$field] = $forms;
            }
        }
        if ($node instanceof Image && str_contains($node->alt ?? '', "\n")) {
            $this->lose($path . '/alt', $this->entries->field($node, $path, 'alt'));
            $changes['alt'] = str_replace("\n", ' ', (string)$node->alt);
        }
        $pairs = $this->read->attrKeyValues($node);
        $spelled = [];
        foreach ($pairs as [$key, $value]) {
            $spelled[] = [$key, str_replace("\n", ' ', $value)];
        }
        $node = $changes === [] ? $node : $this->read->with($node, $changes);

        return $spelled === $pairs ? $node : $this->read->withKeyValues($node, $spelled);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $items
     *
     * @return array<\MarkupCarve\Carve\Writer\CellItem> With each run of texts as one (C2-A-040), and each run of code spans.
     */
    private function joined(array $items): array
    {
        $joined = [];
        $last = -1;
        foreach ($items as $item) {
            $before = $joined[$last] ?? null;
            if ($item->node instanceof Text && $before?->node instanceof Text) {
                $text = $this->read->text($before->node->value . $item->node->value);
                $joined[$last] = new CellItem($text, $before->origins + $item->origins, $this->lost);
            } elseif (
                $item->node instanceof Code && $before?->node instanceof Code
                && !$this->read->hasAny($before->node, self::TEXT_FIELDS)
            ) {
                // C2-W-112: the source holds the second span in the first, which ends with the attributes of the second.
                $path = (string)array_key_first($item->origins);
                $this->lose($path, $this->entries->node($item->node, $path));
                $code = $this->read->withValue($item->node, $before->node->value . $item->node->value);
                $joined[$last] = new CellItem($code, $before->origins, $this->lost);
            } else {
                $joined[++$last] = $item;
            }
        }

        return $joined;
    }

    private function lose(string $path, Diagnostic $entry): void
    {
        $this->losses[$path] ??= $entry;
    }
}
