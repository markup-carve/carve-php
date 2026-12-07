<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Node;

/**
 * C2-W-012, C2-W-117: blocks in a caption or a table cell have no spelling, so the writer writes their text. The slot
 * holds that text as one paragraph in the tree that is written, so it gets the escapes of any other content. Mirrors
 * carve-js `write-flatten.ts`.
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
     * The inline nodes the writer spells that hold no list of inline nodes; `Node::INLINE_PARENTS` has the others.
     *
     * @var array<string, true>
     */
    private const INLINE_LEAVES = [
        'text' => true,
        'soft_break' => true,
        'hard_break' => true,
        'critic_comment' => true,
        'image' => true,
        'footnote_ref' => true,
        'code' => true,
        'literal_inline' => true,
        'math' => true,
        'raw_inline' => true,
        'symbol' => true,
        'mention' => true,
        'snippet_use' => true,
        'tag' => true,
        'autolink' => true,
        'xref' => true,
        'non_breaking_space' => true,
        'smart_punctuation' => true,
        'abbreviation' => true,
        'caption_number' => true,
        'comment' => true,
        'citation_group' => true,
        'ruby' => true,
    ];

    /**
     * The `Node::INLINE_PARENTS` that are blocks.
     *
     * @var array<string, true>
     */
    private const LEAF_BLOCKS = [
        'paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'cell_paragraph' => true,
        'line' => true,
        'citation_definition' => true,
        'leaf_extension' => true,
    ];

    /**
     * C2-W-116: the formatting that is written only around content.
     *
     * @var array<string, true>
     */
    private const NEEDS_CONTENT = [
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
    ];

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
     * @var array<string, array{string, array<mixed>, array<mixed>}> Its path, the paragraph and the written paragraph.
     */
    private array $wrapped = [];

    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     */
    private function __construct(public array $tree, private readonly NodeRead $nodeRead)
    {
    }

    /**
     * The tree with the text of the blocks of each caption and cell that source cannot hold in their place, or null
     * where there is none.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<string, mixed> $tree
     */
    public static function of(NodeRead $nodeRead, array $tree): ?self
    {
        $flat = new self($tree, $nodeRead);
        $children = $nodeRead->children($tree) !== null ? $flat->field($nodeRead->children($tree), '/children') : null;
        if ($children === null) {
            return null;
        }
        $flat->tree = $nodeRead->withChildren($tree, $children);

        return $flat;
    }

    /**
     * The layout record without the entries below a slot whose blocks were replaced.
     *
     * @param array<mixed>|null $layout
     *
     * @return array<mixed>|null
     */
    public function layout(?array $layout): ?array
    {
        if (!is_array($layout['nodes'] ?? null)) {
            return $layout;
        }
        $layout['nodes'] = array_values(array_filter(
            $layout['nodes'],
            fn (mixed $entry): bool => !is_array($entry) || !is_string($entry['path'] ?? null)
                || $this->origin($entry['path']) === $entry['path'],
        ));

        return $layout;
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
                : new Diagnostic($entry->code, $entry->severity, $entry->channel, $entry->message, $origin);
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
        foreach ($located as $entry) {
            if (!isset($own[(string)$entry->path])) {
                $w->losses[] = $entry;
            }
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
            if (!isset($reported[$path]) && TreeEquality::equal($paragraph, $written)) {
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
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<mixed>|null
     */
    private function fields(array $node, string $path): ?array
    {
        $any = false;
        foreach (self::FIELDS as $field) {
            $changed = is_array($node[$field] ?? null) ? $this->field($node[$field], $path . '/' . $field) : null;
            if ($changed !== null) {
                $node[$field] = $changed;
                $any = true;
            }
        }
        $slots = is_array($node['slots'] ?? null) ? $node['slots'] : [];
        foreach ($slots as $name => $blocks) {
            $at = $path . '/slots/' . strtr((string)$name, ['~' => '~0', '/' => '~1']);
            $changed = is_array($blocks) ? $this->field($blocks, $at) : null;
            if ($changed !== null) {
                $slots[$name] = $changed;
                $node['slots'] = $slots;
                $any = true;
            }
        }

        return $any ? $node : null;
    }

    /**
     * @param array<mixed> $value A node or a list of nodes.
     * @param string $path
     *
     * @return array<mixed>|null Null when nothing changed, so an unchanged part is not copied.
     */
    private function field(array $value, string $path): ?array
    {
        if (isset($value['type'])) {
            return $this->changed($value, $path);
        }
        $any = false;
        foreach ($value as $at => $child) {
            $changed = is_array($child) ? $this->changed($child, $path . '/' . $at) : null;
            if ($changed !== null) {
                $value[$at] = $changed;
                $any = true;
            }
        }

        return $any ? $value : null;
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<mixed>|null
     */
    private function changed(array $node, string $path): ?array
    {
        $type = $this->nodeRead->kind($node);
        // A slot that source can hold has one leaf of inline content, so nothing below it is a slot.
        if ($type === NodeType::Caption || $type === NodeType::TableCell) {
            return self::isSpelled($this->nodeRead, $node) ? null : $this->replaced($node, $path);
        }
        if ($type === null || !isset(Node::INLINE_PARENTS[$type->value])) {
            return $this->fields($node, $path);
        }
        $caption = $type === NodeType::Paragraph ? $this->nodeRead->node($node, 'caption') : null;
        $changed = is_array($caption) ? $this->changed($caption, $path . '/caption') : null;
        if ($changed === null) {
            return null;
        }
        $node['caption'] = $changed;

        return $node;
    }

    /**
     * Whether the writer writes nothing for `$nodes` but blanks.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<array<mixed>> $nodes
     */
    private static function areBlank(NodeRead $nodeRead, array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!self::isBlank($nodeRead, $node)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $node
     */
    private static function isBlank(NodeRead $nodeRead, array $node): bool
    {
        $type = $nodeRead->kind($node);
        if ($type === NodeType::Text || $type === NodeType::SoftBreak) {
            return !$nodeRead->has($node, 'attrs') && trim($nodeRead->str($node, 'value'), " \t\r\n") === '';
        }
        $children = self::nodes($nodeRead->children($node));
        if ($type === NodeType::SmallCaps) {
            return self::areBlank($nodeRead, $children);
        }

        return isset(self::NEEDS_CONTENT[$type->value ?? '']) && $children === [] && BraceBlock::of($node) === '';
    }

    /**
     * Whether source can hold the blocks of the slot as they are. C2-B-146: a caption line needs content.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $slot
     */
    private static function isSpelled(NodeRead $nodeRead, array $slot): bool
    {
        $blocks = $nodeRead->childList($slot);
        if (count($blocks) !== 1) {
            return $blocks === [];
        }
        $block = $blocks[0] ?? null;
        $type = is_array($block) ? $nodeRead->kind($block) : null;
        if ($nodeRead->is($slot, NodeType::TableCell)) {
            return $type === NodeType::CellParagraph;
        }

        return $type === NodeType::Paragraph && !$nodeRead->has($block, 'caption')
            && !self::areBlank($nodeRead, self::nodes($nodeRead->children($block)));
    }

    /**
     * @param array<mixed> $slot
     * @param string $path
     *
     * @return array<mixed>
     */
    private function replaced(array $slot, string $path): array
    {
        $slot = LineEndBlanks::below($slot, $path, $this->removed);
        $blocks = self::nodes($this->nodeRead->children($slot));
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
        $paragraph = $this->nodeRead->paragraph($this->placed($content, $at), $inCell);
        $slot = $this->nodeRead->withChildren($slot, [$paragraph]);
        if (!$inCell && count($blocks) === 1 && !$this->nodeRead->is($blocks[0], NodeType::Paragraph)) {
            $sole = self::soleParagraph($this->nodeRead, $blocks[0], $at);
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
            if (!self::isBlank($this->nodeRead, $item->isMadeText() ? $this->nodeRead->text($item->value) : $item->node)) {
                return $content;
            }
        }
        foreach ($content as $item) {
            if ($item->path !== null && $item->type !== NodeType::Text && $item->type !== NodeType::SoftBreak) {
                $this->lose($item->node, $item->path);
            }
        }

        return [];
    }

    /**
     * @param array<mixed> $slot
     * @param array<array<mixed>> $blocks
     * @param string $path
     * @param bool $inCell
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function flattened(array $slot, array $blocks, string $path, bool $inCell): array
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
            } elseif (!$inCell && $sole && isset($block['role'])) {
                $this->lose($block, $here, 'role');
            }
            $parts[] = self::joined($this->parts($block, $here));
        }

        return self::joined($parts);
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string|null $field
     */
    private function lose(array $node, string $path, ?string $field = null): void
    {
        $this->lost[] = [$path, Kinds::name($node), $field];
    }

    /**
     * The parts of `$node` in the order a page shows them: its label and title, the caption of a table, its content, its
     * caption.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<array<\MarkupCarve\Carve\Writer\SlotInline>>
     */
    private function parts(array $node, string $path): array
    {
        $parts = [];
        if (is_string($node['groupLabel'] ?? null)) {
            $parts[] = [SlotInline::text($node['groupLabel'])];
        }
        $parts[] = self::items($node['title'] ?? null, $path . '/title');
        $caption = is_array($node['caption'] ?? null) ? $this->nested($node['caption'], $path . '/caption') : [];
        $isTable = $this->nodeRead->is($node, NodeType::Table);
        if ($isTable) {
            $parts[] = $caption;
        }
        if (isset(Node::INLINE_PARENTS[$this->nodeRead->kind($node)->value ?? ''])) {
            $parts[] = self::items($this->nodeRead->children($node), $path . '/children');
        } else {
            array_push($parts, self::verbatim($this->nodeRead, $node, $path), $this->blocks($node, $path));
        }
        if (!$isTable) {
            $parts[] = $caption;
        }

        return $parts;
    }

    /**
     * C2-A-175: an extension is its fallback.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function blocks(array $node, string $path): array
    {
        $field = $this->nodeRead->is($node, NodeType::BlockExtension) ? 'fallback' : 'children';
        $parts = [];
        foreach (self::nodes($node[$field] ?? null) as $at => $child) {
            $parts[] = $this->nested($child, $path . '/' . $field . '/' . $at);
        }

        return self::joined($parts);
    }

    /**
     * The content of a block below the slot. A line comment would take the block behind it, so it is left out.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private function nested(array $node, string $path): array
    {
        $type = $this->nodeRead->kind($node);
        $name = $type->value ?? '';
        $isComment = $type === NodeType::Comment;
        $inline = isset(self::INLINE_LEAVES[$name]) || (isset(Node::INLINE_PARENTS[$name]) && !isset(self::LEAF_BLOCKS[$name]));
        if ($inline && (!$isComment || ($node['form'] ?? null) === 'braced')) {
            return [new SlotInline($node, $path)];
        }
        $this->lose($node, $path);

        return $isComment ? [] : self::joined($this->parts($node, $path));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private static function verbatim(NodeRead $nodeRead, array $node, string $path): array
    {
        if (!$nodeRead->is($node, NodeType::CodeBlock) && !$nodeRead->is($node, NodeType::RawBlock)) {
            return [];
        }
        // The text of a verbatim block on one line.
        $value = (string)preg_replace('/[ \t\r\n]+/', ' ', $nodeRead->str($node, 'value'));
        $value = (string)preg_replace('/^ | $/D', '', $value);

        return $nodeRead->is($node, NodeType::CodeBlock) ? [SlotInline::text($value)]
            : [new SlotInline(['type' => NodeType::RawInline, 'format' => $nodeRead->str($node, 'format'), 'value' => $value], $path)];
    }

    /**
     * C2-W-012: the contents of former blocks with a space between them.
     *
     * @param array<array<\MarkupCarve\Carve\Writer\SlotInline>> $parts
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private static function joined(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            if (self::isEmpty($part)) {
                continue;
            }
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($last !== null && !$last->isBreak()) {
                $out[] = $last->endsLine() ? new SlotInline(['type' => NodeType::SoftBreak], null) : SlotInline::text(' ');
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
                if (isset(Node::INLINE_PARENTS[$item->type->value ?? ''])) {
                    $items = self::items($this->nodeRead->children($item->node), $item->path . '/children');
                    $item->children = $this->asParsed($items, $inCell);
                }
                $out[] = $item;
            } elseif ($text === null) {
                $text = SlotInline::text($value);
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
     * @return array<array<mixed>>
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
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $block
     * @param string $path
     *
     * @return array{string, array<mixed>}|null
     */
    private static function soleParagraph(NodeRead $nodeRead, array $block, string $path): ?array
    {
        $found = null;
        $pending = [[$path, $block]];
        while ($pending !== []) {
            [$at, $node] = array_pop($pending);
            foreach (self::nodes($nodeRead->children($node)) as $index => $child) {
                $here = $at . '/children/' . $index;
                if (!$nodeRead->is($child, NodeType::Paragraph)) {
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
     * @param mixed $nodes
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\SlotInline>
     */
    private static function items(mixed $nodes, string $path): array
    {
        $items = [];
        foreach (self::nodes($nodes) as $at => $node) {
            $items[] = new SlotInline($node, $path . '/' . $at);
        }

        return $items;
    }

    /**
     * @return array<array<mixed>>
     */
    private static function nodes(mixed $nodes): array
    {
        return is_array($nodes) ? array_filter($nodes, is_array(...)) : [];
    }
}
