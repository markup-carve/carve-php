<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\TaskMark;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\CarveOptionError;
use stdClass;

/**
 * A cohesive part of the ProseMirror renderer.
 *
 * @phpstan-import-type EditorAttributes from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
trait ProseMirrorRendererNodes
{
    /**
     * A host atom owns its marks. Content-bearing host nodes keep the surrounding marks.
     *
     * @param array<string, mixed> $pm
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param string $position
     * @param array<int, EditorNode> $marks
     *
     * @return array<string, mixed>
     */
    private function mappedMarks(array $pm, MappingEntry $entry, string $position, array $marks): array
    {
        if ($position !== 'inline') {
            return $pm;
        }
        if ($entry->marks || $entry->content || isset($pm['content'])) {
            return $this->withMarks($pm, $marks);
        }

        return isset($pm['marks']) ? $this->withMarks($pm, []) : $pm;
    }

    /**
     * The host mark an inline container loads as, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param int $depth
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>|null
     */
    private function loadMappedMark(Node|BlockContent|InlineContent $node, int $depth): ?array
    {
        foreach ($this->mapping['marks'] as $name => $entry) {
            if ($entry->as === null) {
                $fromTree = $entry->fromTree;
                $mark = $fromTree !== null ? $fromTree($node) : null;
                if (is_array($mark)) {
                    $mark = Kit::map($mark);
                    $rawAttrs = $mark['attrs'] ?? null;
                    $attrs = Kit::map($rawAttrs);
                    $rawCarve = $attrs['carve'] ?? null;
                    if ($rawCarve !== null && !is_array($rawCarve) && !$rawCarve instanceof stdClass) {
                        throw new CarveOptionError('mapping', sprintf(
                            'the mark "%s" cannot use a scalar "carve" attribute: it is reserved for source metadata',
                            $name,
                        ));
                    }
                    $carve = Kit::map($rawCarve);
                    $carve['$id'] = ++$this->id;
                    $carve['$depth'] = $depth;
                    if ($rawAttrs instanceof stdClass) {
                        $rawAttrs = clone $rawAttrs;
                        $rawAttrs->carve = $rawCarve instanceof stdClass ? (object)$carve : $carve;
                        $mark['attrs'] = $rawAttrs;
                    } else {
                        $attrs['carve'] = $rawCarve instanceof stdClass ? (object)$carve : $carve;
                        $mark['attrs'] = $attrs;
                    }

                    return $mark;
                }

                continue;
            }
            if (!$node instanceof Span || $entry->as !== Placement::Inline) {
                continue;
            }
            $fields = $this->json->fields($node);
            if (!Kit::declared($entry, $fields, $node->children !== [], false)) {
                continue;
            }
            $attrs = Kit::declaredAttrs($fields);
            $attrs['carve'] = ['$id' => ++$this->id, '$depth' => $depth];

            return ['type' => $name, 'attrs' => $attrs];
        }

        return null;
    }

    /**
     * A block with its caption: the tree keeps the caption as a field of the block.
     *
     * @return array{type: 'carveCaptioned', content: array{EditorNode, EditorNode}}
     */
    private function captioned(Node|BlockContent|InlineContent $node, Caption $caption): array
    {
        $outer = $this->caption;
        $this->caption = true;
        $captionNode = $this->containerNode($caption, $caption->children);
        $this->caption = $outer;
        if ($caption->children === []) {
            $carve = Kit::carveOf($captionNode);
            $carve['$empty'] = true;
            $captionNode['attrs'] = ['carve' => $carve] + Kit::map($captionNode['attrs']);
        }
        // The block without its caption.
        $block = $this->loadMapped($node, 'block', [], true) ?? match (true) {
            $node instanceof Paragraph => $this->textblock($node, $node->children),
            $node instanceof BlockQuote, $node instanceof FigureGroup => $this->containerNode($node, $node->children, ['caption']),
            $node instanceof CodeBlock => $this->codeBlock($node),
            $node instanceof Table => $this->tables->table($node) ?? $this->blockAtom($node, ['caption']),
            default => $this->blockAtom($node, ['caption']),
        };

        return ['type' => 'carveCaptioned', 'content' => [$block, $captionNode]];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<string> $omit
     *
     * @return array{type: 'carveBlock', attrs: array{carve: EditorNode}}
     */
    private function blockAtom(Node|BlockContent|InlineContent $node, array $omit = []): array
    {
        $carve = $this->references->held(array_diff_key($this->json->clean($node), array_flip($omit)));
        $tables = $this->tables->formatsIn($node);
        if ($tables !== []) {
            $carve['$tables'] = $tables;
        }

        return ['type' => 'carveBlock', 'attrs' => ['carve' => $carve]];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<int, EditorNode> $marks
     *
     * @return array<string, mixed>
     */
    private function inlineAtom(Node|BlockContent|InlineContent $node, array $marks): array
    {
        $carve = $this->references->held($this->json->clean($node));

        return $this->withMarks(['type' => 'carveInline', 'attrs' => ['carve' => $carve]], $marks);
    }

    /**
     * @param array<string, mixed> $pm
     * @param array<int, EditorNode> $marks
     *
     * @return array<string, mixed>
     */
    private function withMarks(array $pm, array $marks): array
    {
        if (!isset($pm['marks'])) {
            if ($marks !== []) {
                $pm['marks'] = $marks;
            }

            return $pm;
        }
        $seen = [];
        $unique = [];
        foreach ([...Kit::nodes($pm['marks']), ...$marks] as $mark) {
            $type = Kit::str($mark['type'] ?? null);
            if (strlen($type) === 0 || isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            $unique[] = $mark;
        }
        $pm['marks'] = $unique;

        return $pm;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $children
     * @param array{'$type'?: 'cell_paragraph'} $extra
     *
     * @return array{type: string, attrs: EditorAttributes, content?: EditorNodes}
     */
    private function textblock(Node|BlockContent|InlineContent $node, array $children, array $extra = []): array
    {
        $spec = Kit::TEXTBLOCKS[$node instanceof CellParagraph ? 'paragraph' : $node->type()->value] ?? null;
        if ($spec === null) {
            return $this->blockAtom($node);
        }
        [$name, $owned] = $spec;
        $all = $this->json->fields($node, ['caption']);
        $carve = array_diff_key($all, array_flip($owned)) + $extra;
        // A loaded empty paragraph is content; only one the editor made is a placeholder.
        $type = $node->type()->value;
        $saved = array_map($this->json->clean(...), $children);
        if ($children === [] && ($carve === [] || isset(Kit::NEEDS_CONTENT[$name]))) {
            $carve['$empty'] = true;
        }
        if ($this->edits->loose($saved, $type, $this->caption)) {
            $carve['$loose'] = true;
        }
        if ($node instanceof Paragraph && $node->role !== null) {
            $value = Kit::str($saved[0]['alt'] ?? $saved[0]['value'] ?? null);
            if (str_contains($value, "\n")) {
                $carve['$originalMedia'] = $value;
            }
        }
        if ($node instanceof Paragraph && $this->roles->anyForm($node)) {
            $carve['$anyForm'] = true;
        }
        $attrs = ['carve' => Kit::carveAttr($carve)];
        foreach ($owned as $key) {
            if (array_key_exists($key, $all)) {
                $attrs[$key] = $all[$key];
            }
        }
        $content = $this->inlines($children, $node instanceof CellParagraph);
        if ($node instanceof Paragraph && $node->role === null && isset($this->roles->apply(['children' => $saved], false)['role'])) {
            $this->markInline($content, $attrs);
        }
        $pm = ['type' => $name, 'attrs' => $attrs];
        if ($content !== []) {
            $pm['content'] = $content;
        }

        return $pm;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param array<string> $omit
     *
     * @return array{type: string, attrs: EditorAttributes, content?: EditorNodes}
     */
    private function containerNode(Node|BlockContent|InlineContent $node, array $children, array $omit = []): array
    {
        $spec = Kit::CONTAINERS[$node->type()->value] ?? null;
        if ($spec === null) {
            return $this->blockAtom($node, $omit);
        }
        [$name, $owned] = $spec;
        $title = $node instanceof Div || $node instanceof Admonition || $node instanceof Directive ? $node->title ?? [] : [];
        $all = $this->json->fields($node, $omit);
        $carve = array_diff_key($all, array_flip([...$owned, ...($title !== [] ? ['title'] : [])]));
        $attrs = ['carve' => Kit::carveAttr($carve)];
        foreach ($owned as $key) {
            if (array_key_exists($key, $all)) {
                $attrs[$key] = $all[$key];
            }
        }
        if ($children === [] && isset(Kit::NEEDS_CONTENT[$name])) {
            $attrs['carve'] = $carve + ['$empty' => true];
        }
        $content = $this->blocks($children);
        if ($title !== []) {
            $inlines = $this->inlines($title);
            $saved = array_map($this->json->clean(...), $title);
            $heading = ['type' => 'carveTitle'];
            if ($this->edits->title($saved) !== $saved) {
                $heading['attrs'] = ['carve' => ['$loose' => true]];
            }
            array_unshift($content, $heading + ($inlines !== [] ? ['content' => $inlines] : []));
        }

        return ['type' => $name, 'attrs' => $attrs, 'content' => $content];
    }

    /**
     * @return array{type: string, attrs: EditorAttributes, content?: EditorNodes}
     */
    private function codeLike(Comment|RawBlock|Frontmatter $node): array
    {
        $name = Kit::CODE_BLOCKS[$node->type()->value] ?? null;
        if ($name === null) {
            return $this->blockAtom($node);
        }
        $carve = $this->json->fields($node, ['value']);
        if (!$node instanceof Comment && $node->value !== '' && !str_ends_with($node->value, "\n")) {
            $carve['$newline'] = false;
        }
        $form = $carve['form'] ?? null;
        if (
            ($form === 'line' && preg_match('/[ \t]$|\n/', $node->value))
            || ($form === 'braced' && str_contains($node->value, "\n"))
        ) {
            $carve['$loose'] = true;
        }
        $pm = ['type' => $name, 'attrs' => ['carve' => Kit::carveAttr($carve)]];
        if ($node->value !== '') {
            $pm['content'] = [['type' => 'text', 'text' => $node->value]];
        }

        return $pm;
    }

    /**
     * @return array{type: 'codeBlock', attrs: EditorAttributes, content?: EditorNodes}
     */
    private function codeBlock(CodeBlock $node): array
    {
        $value = $node->value;
        $newline = str_ends_with($value, "\n");
        $text = $newline && !str_ends_with($value, "\n\n") ? substr($value, 0, -1) : $value;
        $carve = $this->json->fields($node, ['value', 'syntax', 'caption']);
        if (!$newline) {
            $carve['$newline'] = false;
        }
        $pm = ['type' => 'codeBlock', 'attrs' => ['language' => $node->syntax, 'carve' => Kit::carveAttr($carve)]];
        if ($text !== '') {
            $pm['content'] = [['type' => 'text', 'text' => $text]];
        }

        return $pm;
    }

    /**
     * @return array{type: string, attrs: EditorAttributes, content?: EditorNodes}
     */
    private function listNode(ListNode $node): array
    {
        $items = array_values(array_filter(
            $node->children,
            static fn (Node|BlockContent|InlineContent $item): bool => $item instanceof ListItem,
        ));
        if ($items === [] || count($items) !== count($node->children)) {
            return $this->blockAtom($node);
        }
        $tasks = array_filter($items, static fn (ListItem $item): bool => $item->task === null) === [];
        $ordered = $node->marker instanceof ListNodeMarkerOrdered ? $node->marker : null;
        $type = $tasks ? 'taskList' : ($ordered !== null && $ordered->kind === 'ordered' ? 'orderedList' : 'bulletList');
        $attrs = ['carve' => Kit::carveAttr($this->json->fields($node))];
        if ($type === 'orderedList') {
            $attrs['start'] = $ordered->start ?? 1;
        }
        $content = [];
        foreach ($items as $item) {
            $content[] = $this->listItem($item, $tasks);
        }

        return ['type' => $type, 'attrs' => $attrs, 'content' => $content];
    }

    /**
     * @return array{type: 'taskItem'|'listItem', attrs: EditorAttributes, content: EditorNodes}
     */
    private function listItem(ListItem $item, bool $tasks): array
    {
        $itemFields = $this->json->fields($item);
        if ($item->children === []) {
            $itemFields['$empty'] = true;
        }
        $itemAttrs = ['carve' => Kit::carveAttr($itemFields)];
        if ($tasks) {
            $itemAttrs['checked'] = $item->task?->mark === TaskMark::X;
        }
        // Tiptap items start with a paragraph; an empty one, which the way back drops, leads any other block.
        $blocks = $this->blocks($item->children);
        if ($blocks[0]['type'] !== 'paragraph') {
            array_unshift($blocks, ['type' => 'paragraph']);
        }

        return ['type' => $tasks ? 'taskItem' : 'listItem', 'attrs' => $itemAttrs, 'content' => $blocks];
    }

    /**
     * Definition lists and line blocks: their children are their own node types and comments.
     *
     * @return array{type: string, attrs: EditorAttributes, content?: EditorNodes}
     */
    private function ownTypedChildren(DefinitionList|LineBlock $node, string $name): array
    {
        if ($node->children === []) {
            return $this->blockAtom($node);
        }

        $carve = $this->json->fields($node);
        if ($node instanceof DefinitionList && $node->children[0]->type()->value !== 'definition_term') {
            $carve['$loose'] = true;
        }

        return [
            'type' => $name,
            'attrs' => ['carve' => Kit::carveAttr($carve)],
            'content' => array_map($this->block(...), $node->children),
        ];
    }

    /**
     * The ProseMirror content of a table cell: its cell paragraphs as paragraphs, other blocks as blocks.
     *
     * @return array<int, EditorNode>
     */
    private function cellContent(TableCell $cell): array
    {
        $content = [];
        foreach ($cell->children as $child) {
            $content[] = $child instanceof CellParagraph
                ? $this->textblock($child, $child->children, ['$type' => 'cell_paragraph'])
                : $this->block($child);
        }

        return $content;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param bool $cell
     *
     * @return array<int, EditorNode>
     */
    private function inlines(array $children, bool $cell = false): array
    {
        $out = [];
        $this->pushInlines($children, [], [], $out, $cell);

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param array<int, EditorNode> $marks
     * @param array<string, true> $open
     * @param array<int, EditorNode> $out
     * @param bool $cell
     */
    private function pushInlines(array $children, array $marks, array $open, array &$out, bool $cell = false): void
    {
        foreach ($children as $child) {
            $inner = $this->kinds->inner($child);
            $hostMark = $inner !== [] ? $this->loadMappedMark($child, count($marks)) : null;
            $hostName = Kit::str($hostMark['type'] ?? null);
            if ($hostMark !== null && !isset($open[$hostName])) {
                $this->pushInlines($inner, [...$marks, $hostMark], $open + [$hostName => true], $out);

                continue;
            }
            $hostNode = $this->loadMapped($child, 'inline', $marks);
            if ($hostNode !== null) {
                $out[] = $hostNode;

                continue;
            }
            $spec = Kit::MARKS[$child->type()->value] ?? null;
            if ($spec !== null && $inner !== [] && !isset($open[$spec[0]])) {
                [$mark, $owned] = $spec;
                $all = $this->json->fields($child);
                $carve = array_diff_key($all, array_flip($owned));
                $carve['$id'] = ++$this->id;
                $carve['$depth'] = count($marks);
                if ($child instanceof Link) {
                    $carve = $this->references->mark($carve);
                }
                $attrs = ['carve' => $carve];
                foreach ($owned as $key) {
                    $attrs[$key] = $all[$key] ?? null;
                }
                if ($child instanceof Link && $this->denied($child->href)) {
                    $carve['href'] = $attrs['href'] ?? null;
                    $attrs['carve'] = $carve;
                    $attrs['href'] = null;
                }
                $this->pushInlines($inner, [...$marks, ['type' => $mark, 'attrs' => $attrs]], $open + [$mark => true], $out);

                continue;
            }
            $out[] = $this->leaf($child, $marks, $cell);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<int, EditorNode> $marks
     * @param bool $cell
     *
     * @return array<string, mixed>
     */
    private function leaf(Node|BlockContent|InlineContent $node, array $marks, bool $cell): array
    {
        return match (true) {
            $node instanceof Text => $this->loadText($node, $marks, $cell),
            $node instanceof Code => $this->code($node, $marks),
            $node instanceof HardBreak => $this->withMarks(
                ['type' => 'hardBreak', 'attrs' => ['carve' => Kit::carveAttr($this->json->fields($node))]],
                $marks,
            ),
            $node instanceof SoftBreak => $this->withMarks(
                ['type' => 'carveSoftBreak', 'attrs' => ['carve' => Kit::carveAttr($this->json->fields($node))]],
                $marks,
            ),
            $node instanceof Image => $this->withMarks($this->image($node), $marks),
            $node instanceof Math => $this->withMarks([
                'type' => 'carveMath',
                'attrs' => [
                    'value' => $node->value,
                    'display' => $node->display,
                    'carve' => Kit::carveAttr($this->json->fields($node, ['value', 'display'])),
                ],
            ], $marks),
            $node instanceof FootnoteRef => $this->withMarks([
                'type' => 'carveFootnoteRef',
                'attrs' => [
                    'key' => $node->key,
                    'carve' => Kit::carveAttr($this->json->fields($node, ['key', 'namespace'])),
                ],
            ], $marks),
            default => $this->inlineAtom($node, $marks),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Code $node
     * @param array<int, EditorNode> $marks
     *
     * @return array<string, mixed>
     */
    private function code(Code $node, array $marks): array
    {
        if ($node->value === '') {
            return $this->inlineAtom($node, $marks);
        }
        $carve = $this->json->fields($node, ['value']);
        $carve['$id'] = ++$this->id;
        $carve['$depth'] = count($marks);

        return ['type' => 'text', 'text' => $node->value, 'marks' => [...$marks, ['type' => 'code', 'attrs' => ['carve' => $carve]]]];
    }

    /**
     * @return array{type: 'image', attrs: EditorAttributes}
     */
    private function image(Image $node): array
    {
        $denied = $this->denied($node->src);
        $fields = $this->json->fields($node, $denied ? ['alt', 'tooltip'] : ['src', 'alt', 'tooltip']);

        if ($node->alt !== null && str_contains($node->alt, "\n")) {
            $fields['$originalAlt'] = $node->alt;
        }

        return [
            'type' => 'image',
            'attrs' => [
                'src' => $denied ? null : $node->src,
                'alt' => $node->alt,
                'title' => $node->tooltip,
                'carve' => Kit::carveAttr($this->references->mark($fields)),
            ],
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Text $node
     * @param array<int, EditorNode> $marks
     * @param bool $cell
     *
     * @return array<string, mixed>
     */
    private function loadText(Text $node, array $marks, bool $cell): array
    {
        $fields = $this->json->fields($node, ['value']);
        if ($node->value === '' || ((!$cell || $fields !== []) && str_contains($node->value, "\n"))) {
            return $this->inlineAtom($node, $marks);
        }
        if ($fields !== []) {
            $marks[] = ['type' => 'carveTextData', 'attrs' => ['carve' => $fields]];
        }

        return $this->withMarks(['type' => 'text', 'text' => $node->value], $marks);
    }

    /**
     * @param array<int, EditorNode> $content
     * @param array<string, mixed> $attrs
     */
    private function markInline(array &$content, array &$attrs): void
    {
        foreach ($content as &$child) {
            if (in_array($child['type'] ?? null, ['image', 'carveMath'], true) && isset($child['attrs'])) {
                $attrsOfChild = Kit::map($child['attrs']);
                $attrsOfChild['carve'] = Kit::carveOf($child) + ['$inline' => true];
                $child['attrs'] = $attrsOfChild;

                return;
            }
        }
        $attrs['carve'] = Kit::map($attrs['carve'] ?? null) + ['$inline' => true];
    }
}
