<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;

/**
 * C2-W-012, C2-W-117: blocks in a caption or a table cell have no spelling, so the writer writes their text. The slot
 * holds that text as one paragraph in the tree that is written, so it gets the escapes of any other content. Mirrors
 * carve-js `write-flatten.ts`. Each change is a copy of the nodes on its path, so the tree passed in stays as it is.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class FlatSlots
{
    /**
     * The fields that can hold a caption or a table cell at some depth.
     *
     * @var array<string>
     */
    private const FIELDS = ['children', 'caption', 'fallback'];

    /**
     * The path in the supplied tree of each node the pass made or moved, by its path in the written tree. Null for text,
     * whose loss is that of the block around it, which has its own report.
     *
     * @var array<string, string|null>
     */
    private array $origins = [];

    /**
     * @var array<array{string, string, string|null}> Path, type and field.
     */
    private array $lost = [];

    /**
     * @var array<string, array<int>> The texts `LineEndBlanks` dropped from the slots, by the path of their list.
     */
    private array $removed = [];

    /**
     * The only paragraph below the only block of a caption, by the path of the paragraph written for it.
     *
     * @var array<string, array{string, \MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node}>
     *   Its path, the paragraph and the written paragraph.
     */
    private array $wrapped = [];

    /**
     * Whether a caption, a term or a paragraph that it leaves in place holds a soft break that `LeadBreaks` takes out.
     */
    private bool $leadBreaks = false;

    /**
     * The children of the root with the text of the blocks in place; the caller copies the root with them.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public array $children = [];

    /**
     * The marks of the cells it leaves in place.
     */
    private readonly CellMarks $marks;

    private readonly BlankNodes $blanks;

    private readonly RowBreakLimit $limit;

    private readonly LostLines $lines;

    /**
     * Whether the other cells of the table wait for the pass behind the one that writes its blocks flat.
     */
    private bool $waits = false;

    private function __construct(private readonly NodeRead $nodeRead, ?Layout $layout, ?TextWriteContext $text)
    {
        $this->blanks = new BlankNodes($nodeRead);
        $rows = new RecordedRows($layout);
        $this->marks = new CellMarks($nodeRead);
        $this->limit = new RowBreakLimit($nodeRead, $rows);
        $this->lines = new LostLines($nodeRead, $rows, $this->marks, $text);
    }

    /**
     * The pass over the children of `$tree`: the text of the blocks of each caption and cell that source cannot hold
     * in their place and the marks of a cell split around its hard breaks, or null where there is none.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param bool $leadBreaks Set to whether `LeadBreaks` has a break to take out.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $text The context of the write, which gets the blanks to write.
     */
    public static function of(
        NodeRead $nodeRead,
        Node $tree,
        bool &$leadBreaks = false,
        ?Layout $layout = null,
        ?TextWriteContext $text = null,
    ): ?self {
        $flat = new self($nodeRead, $layout, $text);
        $children = $nodeRead->children($tree);
        $children = $children !== null ? $flat->list($children, '/children') : null;
        $leadBreaks = $flat->leadBreaks;
        if ($children === null) {
            return null;
        }
        $flat->children = $children;
        foreach ($flat->marks->split as $path => $mark) {
            $flat->lose($mark, (string)$path);
        }
        foreach ($flat->lines->losses($flat->limit->lost) as [$path, $node, $field]) {
            $flat->lose($node, $path, $field);
        }
        $text?->addLineBlanks($flat->lines->blanks);

        return $flat;
    }

    /**
     * The layout record without the entries below a slot whose blocks were replaced.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return \MarkupCarve\Carve\Layout\Layout|null
     */
    public function layout(?Layout $layout): ?Layout
    {
        return LineEndBlanks::remapLayout($this->marks->layout($layout?->withNodes(array_values(array_filter(
            $layout->nodes,
            fn (LayoutNode $entry): bool => $this->slotOrigin($entry->path) === $entry->path,
        )))), $this->lines->removed);
    }

    /**
     * The losses of the written tree at their places in the supplied one, with those of the replaced blocks.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(array $entries): array
    {
        $reported = [];
        $located = [];
        foreach ($entries as $entry) {
            $path = $entry->path;
            $origin = $path === null ? null : $this->origin($path);
            if ($path !== null && $origin === null) {
                continue;
            }
            for ($at = (string)$path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $reported[$at] = true;
            }
            $located[] = $origin === $path ? $entry
                : new Diagnostic(new RecordCode($entry->code->value), $entry->severity, $entry->channel, $entry->message, $origin);
        }
        $survives = $this->surviving($reported);
        $w = new State([], false, false);
        foreach ($this->lost as [$path, $type, $field]) {
            if (!isset($survives[$path])) {
                $w->lose(LineEndBlanks::suppliedPath($path, $this->removed), $type, $field);
            }
        }
        $own = [];
        foreach ($w->losses as $loss) {
            $own[(string)$loss->path] = true;
        }
        // The parts of a split mark have the losses of its fields once each.
        $known = [];
        foreach ($located as $entry) {
            $key = $entry->code->value . ' ' . $entry->path;
            if (!isset($own[(string)$entry->path]) && ($entry->path === null || !isset($known[$key]))) {
                $w->losses[] = $entry;
            }
            $known[$key] = true;
        }

        return $w->losses;
    }

    /**
     * C2-W-124: a wrapper of one paragraph is the only loss where the paragraph reads back.
     *
     * @param array<string, true> $reported The written paths with a loss at or below them.
     *
     * @return array<string, true>
     */
    private function surviving(array $reported): array
    {
        $survives = [];
        foreach ($this->wrapped as $path => [$origin, $paragraph, $written]) {
            if (!isset($reported[$path]) && $this->nodeRead->equal($paragraph, $written)) {
                $survives[$origin] = true;
            }
        }

        return $survives;
    }

    /**
     * The path in the supplied tree of `$path` in the written one; null where it is that of text the pass made.
     */
    private function origin(string $path): ?string
    {
        $path = $this->lines->origin($path);

        return $path === null ? null : $this->slotOrigin($this->marks->origin($path));
    }

    private function slotOrigin(string $path): ?string
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (array_key_exists($at, $this->origins)) {
                $origin = $this->origins[$at];

                return $origin === null ? null
                    : LineEndBlanks::suppliedPath($origin . substr($path, strlen($at)), $this->removed);
            }
        }

        return $path;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Ast\Node|null Null when nothing changed.
     */
    private function fields(Node $node, string $path): ?Node
    {
        $changes = [];
        foreach (self::FIELDS as $field) {
            $one = $this->nodeRead->node($node, $field);
            $list = $one === null ? $this->nodeRead->nodes($node, $field) : null;
            $at = $path . '/' . $field;
            $changed = $one !== null ? $this->changed($one, $at) : ($list !== null ? $this->list($list, $at) : null);
            if ($changed !== null) {
                $changes[$field] = $changed;
            }
        }
        $node = $changes === [] ? $node : $this->nodeRead->with($node, $changes);
        $slots = $this->nodeRead->slots($node);
        $any = false;
        foreach ($slots as $name => $blocks) {
            $changed = $this->list($blocks, $path . '/slots/' . strtr($name, ['~' => '~0', '/' => '~1']));
            if ($changed !== null) {
                $slots[$name] = $changed;
                $any = true;
            }
        }

        return $any ? $this->nodeRead->withSlots($node, $slots) : ($changes === [] ? null : $node);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null Null when nothing changed, so an
     *   unchanged part is not copied.
     */
    private function list(array $nodes, string $path): ?array
    {
        $any = false;
        foreach ($nodes as $at => $child) {
            $changed = $this->changed($child, $path . '/' . $at);
            if ($changed !== null) {
                $nodes[$at] = $changed;
                $any = true;
            }
        }

        return $any ? $nodes : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function changed(Node $node, string $path): ?Node
    {
        $type = $this->nodeRead->kind($node);
        // A slot that source can hold has one leaf of inline content, so nothing below it is a slot.
        if ($type === NodeType::TableCell) {
            return $this->cell($node, $path);
        }
        if ($type === NodeType::Caption) {
            if (!$this->isSpelled($node)) {
                return $this->replaced($node, $path);
            }
            $this->leadBreaks = $this->leadBreaks || (new LeadBreaks($this->nodeRead))->leadsCaption($node);

            return null;
        }
        if ($type === null || !$this->nodeRead->holdsInlines($type)) {
            return $type === NodeType::Table ? $this->table($node, $path) : $this->fields($node, $path);
        }

        $this->leadBreaks = $this->leadBreaks
            || ($type === NodeType::Paragraph && (new LeadBreaks($this->nodeRead))->leadsParagraph($node))
            || ($type === NodeType::DefinitionTerm && (new LeadBreaks($this->nodeRead))->leadsTerm($node));

        $written = $this->lines->leaf($node, $path);

        return $type === NodeType::Paragraph ? $this->withCaption($node, $path, $written) : $written;
    }

    private function table(Node $table, string $path): ?Node
    {
        $limited = $this->limit->table($table, $path);
        if ($this->limit->isPlain) {
            return $this->withCaption($table, $path, null);
        }
        $outer = $this->waits;
        $this->waits = $this->limit->holdsBlocks;
        $changed = $this->fields($limited ?? $table, $path) ?? $limited;
        $this->waits = $outer;

        return $changed;
    }

    private function cell(Node $cell, string $path): ?Node
    {
        if ($this->nodeRead->isTextCell($cell)) {
            return null;
        }
        if (!$this->isSpelled($cell)) {
            return $this->replaced($cell, $path);
        }
        if ($this->waits) {
            return null;
        }
        $split = $this->marks->cell($cell, $path);

        return $this->lines->cell($split ?? $cell, $path) ?? $split;
    }

    /**
     * `$written`, or `$node` where that is null, with its caption changed; `$written` where the caption stays as it is.
     */
    private function withCaption(Node $node, string $path, ?Node $written): ?Node
    {
        $caption = $this->nodeRead->node($node, 'caption');
        $changed = $caption !== null ? $this->changed($caption, $path . '/caption') : null;

        return $changed === null ? $written : $this->nodeRead->with($written ?? $node, ['caption' => $changed]);
    }

    /**
     * Whether source can hold the blocks of the slot as they are. C2-B-146: a caption line needs content.
     *
     * @param \MarkupCarve\Carve\Ast\Node $slot
     */
    private function isSpelled(Node $slot): bool
    {
        $blocks = $this->nodeRead->childList($slot);
        if (count($blocks) !== 1) {
            return $blocks === [];
        }
        $block = $blocks[0] ?? null;
        $type = $this->nodeRead->kind($block);
        if ($this->nodeRead->is($slot, NodeType::TableCell)) {
            return $type === NodeType::CellParagraph;
        }

        return $type === NodeType::Paragraph && !$this->nodeRead->has($block, 'caption')
            && !$this->blanks->areBlank($this->nodeRead->childList($block));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $slot
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Ast\Node
     */
    private function replaced(Node $slot, string $path): Node
    {
        $slot = LineEndBlanks::below($slot, $path, $this->removed);
        $blocks = $this->nodeRead->childList($slot);
        $inCell = $this->nodeRead->is($slot, NodeType::TableCell);
        $content = self::trimmed($this->asParsed($this->flattened($slot, $blocks, $path, $inCell), $inCell));
        $slot = $this->nodeRead->withChildren($slot, []);
        if (!$inCell) {
            $content = $this->captionContent($content);
        }
        if ($content === []) {
            return $slot;
        }
        $at = $path . '/children/0';
        $this->origins[$at] = $inCell ? $path : $at;
        $slot = $this->nodeRead->withChildren($slot, [$this->nodeRead->paragraph($this->placed($content, $at), $inCell)]);
        $paragraph = $this->nodeRead->childList($slot)[0];
        if (!$inCell && count($blocks) === 1 && !$this->nodeRead->is($blocks[0], NodeType::Paragraph)) {
            $sole = $this->soleParagraph($blocks[0], $at);
            if ($sole !== null) {
                $this->wrapped[$at] = [$sole[0], $sole[1], $paragraph];
            }
        }

        return $slot;
    }

    /**
     * The content of a caption, or nothing where all of it is blank, which reports the nodes it had.
     *
     * @param array<\MarkupCarve\Carve\Writer\SlotInline> $content
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function captionContent(array $content): array
    {
        foreach ($content as $item) {
            // A made text holds the merged value of the texts it stands for.
            if (!$this->blanks->isBlank($item->isMadeText() ? $this->nodeRead->text($item->value) : $item->node)) {
                return $content;
            }
        }
        foreach ($content as $item) {
            if ($item->path !== null) {
                $this->loseBlank($item->node, $item->path);
            }
        }

        return [];
    }

    /**
     * The loss of a node that writes nothing but blanks. That of small caps does not cover what they hold (C2-A-175).
     */
    private function loseBlank(Node $node, string $path): void
    {
        $type = $this->nodeRead->kind($node);
        if ($type === NodeType::Text || $type === NodeType::SoftBreak) {
            return;
        }
        $this->lose($node, $path);
        foreach ($type === NodeType::SmallCaps ? $this->nodeRead->childList($node) : [] as $at => $child) {
            $this->loseBlank($child, $path . '/children/' . $at);
        }
        foreach ($type === NodeType::SmallCaps ? [] : (new HeldExtensions($this->nodeRead))->in($node, $path) as $below => $held) {
            $this->lose($held, $below);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $slot
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path
     * @param bool $inCell
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function flattened(Node $slot, array $blocks, string $path, bool $inCell): array
    {
        $sole = count($blocks) === 1;
        if ($inCell || !$sole) {
            $this->lose($slot, $path);
        }
        $parts = [];
        foreach ($blocks as $at => $block) {
            $here = $path . '/children/' . $at;
            if (!$inCell && !$this->nodeRead->is($block, NodeType::Paragraph)) {
                $this->lose($block, $here);
            } elseif (!$inCell && $sole && $this->nodeRead->has($block, 'role')) {
                $this->lose($block, $here, 'role');
            }
            $parts[] = $this->joined($this->parts($block, $here));
        }

        return $this->joined($parts);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string|null $field
     */
    private function lose(Node $node, string $path, ?string $field = null): void
    {
        $this->lost[] = [$path, Kinds::name($node), $field];
    }

    /**
     * The parts of `$node` in the order a page shows them: its label and title, the caption of a table, its content, its
     * caption.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<array<\MarkupCarve\Carve\Writer\SlotInline>>
     */
    private function parts(Node $node, string $path): array
    {
        $parts = [];
        $label = $this->nodeRead->string($node, 'groupLabel');
        if ($label !== null) {
            $parts[] = [SlotInline::text($this->nodeRead, $label)];
        }
        $parts[] = $this->items($this->nodeRead->nodes($node, 'title') ?? [], $path . '/title');
        $caption = $this->nodeRead->node($node, 'caption');
        $caption = $caption !== null ? $this->nested($caption, $path . '/caption') : [];
        $isTable = $this->nodeRead->is($node, NodeType::Table);
        if ($isTable) {
            $parts[] = $caption;
        }
        if ($this->nodeRead->holdsInlines($this->nodeRead->kind($node))) {
            $parts[] = $this->items($this->nodeRead->childList($node), $path . '/children');
        } else {
            array_push($parts, $this->verbatim($node, $path), $this->blocks($node, $path));
        }
        if (!$isTable) {
            $parts[] = $caption;
        }

        return $parts;
    }

    /**
     * C2-A-175: an extension is its fallback.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function blocks(Node $node, string $path): array
    {
        $field = $this->nodeRead->is($node, NodeType::BlockExtension) ? 'fallback' : 'children';
        $parts = [];
        foreach ($this->nodeRead->nodes($node, $field) ?? [] as $at => $child) {
            $parts[] = $this->nested($child, $path . '/' . $field . '/' . $at);
        }

        return $this->joined($parts);
    }

    /**
     * The content of a block below the slot. A line comment would take the block behind it, so it is left out.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function nested(Node $node, string $path): array
    {
        $type = $this->nodeRead->kind($node);
        $isComment = $type === NodeType::Comment;
        $inline = self::isInlineLeaf($type) || ($this->nodeRead->holdsInlines($type) && !self::isLeafBlock($type));
        if ($inline && (!$isComment || $this->nodeRead->form($node) === 'braced')) {
            return [SlotInline::of($this->nodeRead, $node, $path)];
        }
        $this->lose($node, $path);

        return $isComment ? [] : $this->joined($this->parts($node, $path));
    }

    /**
     * The inline nodes the writer spells that hold no list of inline nodes; `NodeRead::holdsInlines()` has the others.
     */
    private static function isInlineLeaf(?NodeType $type): bool
    {
        return match ($type) {
            NodeType::Text, NodeType::SoftBreak, NodeType::HardBreak, NodeType::CriticComment, NodeType::Image,
            NodeType::FootnoteRef, NodeType::Code, NodeType::LiteralInline, NodeType::Math, NodeType::RawInline,
            NodeType::Symbol, NodeType::Mention, NodeType::SnippetUse, NodeType::Tag, NodeType::Autolink, NodeType::Xref,
            NodeType::NonBreakingSpace, NodeType::SmartPunctuation, NodeType::Abbreviation, NodeType::CaptionNumber,
            NodeType::Comment, NodeType::CitationGroup, NodeType::Ruby => true,
            default => false,
        };
    }

    /**
     * The kinds with inline children that are blocks.
     */
    private static function isLeafBlock(?NodeType $type): bool
    {
        return match ($type) {
            NodeType::Paragraph, NodeType::Heading, NodeType::DefinitionTerm, NodeType::CellParagraph, NodeType::Line,
            NodeType::CitationDefinition, NodeType::LeafExtension => true,
            default => false,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function verbatim(Node $node, string $path): array
    {
        if (!$this->nodeRead->is($node, NodeType::CodeBlock) && !$this->nodeRead->is($node, NodeType::RawBlock)) {
            return [];
        }
        // The text of a verbatim block on one line.
        $value = (string)preg_replace('/[ \t\r\n]+/', ' ', $this->nodeRead->str($node, 'value'));
        $value = (string)preg_replace('/^ | $/D', '', $value);

        return $this->nodeRead->is($node, NodeType::CodeBlock) ? [SlotInline::text($this->nodeRead, $value)]
            : [SlotInline::of($this->nodeRead, $this->nodeRead->rawInline($this->nodeRead->str($node, 'format'), $value), $path)];
    }

    /**
     * C2-W-012: the contents of former blocks with a space between them.
     *
     * @param array<array<\MarkupCarve\Carve\Writer\SlotInline>> $parts
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function joined(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            if (self::isEmpty($part)) {
                continue;
            }
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($last !== null && !$last->isBreak()) {
                $out[] = $last->endsLine()
                    ? SlotInline::of($this->nodeRead, $this->nodeRead->softBreak(), null)
                    : SlotInline::text($this->nodeRead, ' ');
            }
            array_push($out, ...$part);
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\SlotInline> $part
     */
    private static function isEmpty(array $part): bool
    {
        foreach ($part as $item) {
            if ($item->type !== NodeType::Text || $item->value !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * The content as a parse gives it: one node for each run of text.
     *
     * @param array<\MarkupCarve\Carve\Writer\SlotInline> $items
     * @param bool $inCell
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function asParsed(array $items, bool $inCell): array
    {
        $out = [];
        $text = null;
        foreach ($items as $item) {
            $value = $item->type === NodeType::Text && !$this->nodeRead->has($item->node, 'attrs') ? $item->value : null;
            if ($inCell && $item->endsLine()) {
                $value = $this->lineEndValue($item, $text);
            }
            if ($value === null) {
                $text = null;
                if ($this->nodeRead->holdsInlines($item->type)) {
                    $items = $this->items($this->nodeRead->childList($item->node), $item->path . '/children');
                    $item->children = $this->asParsed($items, $inCell);
                }
                $out[] = $item;
            } elseif ($text === null) {
                $text = SlotInline::text($this->nodeRead, $value);
                $out[] = $text;
            } else {
                $text->value .= $value;
            }
        }

        return $out;
    }

    /**
     * C2-I-102: the content of a cell stands on one line, so what ends a line there is a space after `$text`.
     */
    private function lineEndValue(SlotInline $item, ?SlotInline $text): string
    {
        if ($item->path !== null && !$item->isBreak()) {
            $this->lose($item->node, $item->path);
        } elseif ($item->path !== null && $this->nodeRead->has($item->node, 'attrs')) {
            $this->lose($item->node, $item->path, 'attrs');
        }

        return $text !== null && str_ends_with($text->value, ' ') ? '' : ' ';
    }

    /**
     * Takes the spaces off both ends of `$content`, where the pass made its texts.
     *
     * @param array<\MarkupCarve\Carve\Writer\SlotInline> $content
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private static function trimmed(array $content): array
    {
        $first = $content[0] ?? null;
        if ($first !== null && $first->isMadeText()) {
            $first->value = ltrim($first->value, " \t");
        }
        $last = $content[count($content) - 1] ?? null;
        if ($last !== null && $last->isMadeText()) {
            $last->value = rtrim($last->value, " \t");
        }

        return array_values(array_filter(
            $content,
            static fn (SlotInline $item): bool => $item->type !== NodeType::Text || $item->value !== '',
        ));
    }

    /**
     * The nodes of `$items`, whose origins it records below `$path`.
     *
     * @param array<\MarkupCarve\Carve\Writer\SlotInline> $items
     * @param string $path
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function placed(array $items, string $path): array
    {
        $nodes = [];
        foreach ($items as $at => $item) {
            $here = $path . '/children/' . $at;
            $this->origins[$here] = $item->path;
            $node = $item->isMadeText() ? $this->nodeRead->text($item->value) : $item->node;
            if ($item->children !== null) {
                $node = $this->nodeRead->withChildren($node, $this->placed($item->children, $here));
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * The only paragraph below `$block` and its path, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node $block
     * @param string $path
     *
     * @return array{string, \MarkupCarve\Carve\Ast\Node}|null
     */
    private function soleParagraph(Node $block, string $path): ?array
    {
        $found = null;
        $pending = [[$path, $block]];
        while ($pending !== []) {
            [$at, $node] = array_pop($pending);
            foreach ($this->nodeRead->childList($node) as $index => $child) {
                $here = $at . '/children/' . $index;
                if (!$this->nodeRead->is($child, NodeType::Paragraph)) {
                    $pending[] = [$here, $child];
                } elseif ($found !== null) {
                    return null;
                } else {
                    $found = [$here, $child];
                }
            }
        }

        return $found;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function items(array $nodes, string $path): array
    {
        $items = [];
        foreach ($nodes as $at => $node) {
            $items[] = SlotInline::of($this->nodeRead, $node, $path . '/' . $at);
        }

        return $items;
    }
}
