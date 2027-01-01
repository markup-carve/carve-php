<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-B-146, C2-W-117: the caption line needs content, so the soft breaks that lead a caption of one paragraph are left
 * out and reported. A caption left with nothing is written without content, which loses it. The same goes for a paragraph,
 * in front of which such a break would leave a blank line; one with nothing else keeps its breaks and loses them. Each
 * change is a copy of the nodes on its path, so the tree passed in stays as it is.
 *
 * @internal
 */
final class LeadBreaks
{
    /**
     * The fields that can hold a caption or a paragraph at some depth, as `FlatSlots` walks them.
     *
     * @var array<string>
     */
    private const FIELDS = ['children', 'caption', 'fallback'];

    /**
     * The fields that the attribute line of a paragraph spells.
     *
     * @var array<string>
     */
    private const LINE_FIELDS = ['attrs', 'lang'];

    /**
     * @var array<array{string, string, string|null}> The path, type and field of each loss.
     */
    private array $dropped = [];

    /**
     * @var array<string, array<int>> The indexes of the dropped breaks, by the path of their list.
     */
    private array $removed = [];

    public function __construct(private readonly NodeRead $nodeRead)
    {
    }

    /**
     * The children of the root without the dropped breaks, which the caller copies the root with; null where no
     * caption or paragraph starts with a soft break.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    public function children(Node $tree): ?array
    {
        $children = $this->nodeRead->children($tree);

        return $children !== null ? $this->list($children, '/children') : null;
    }

    /**
     * The layout record with each node path moved past the dropped breaks.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     */
    public function layout(?Layout $layout): ?Layout
    {
        return LineEndBlanks::remapLayout($layout, $this->removed);
    }

    /**
     * The losses of the written tree at their places in the supplied one, with those of the dropped breaks.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(array $entries): array
    {
        $w = new State([], false, false);
        foreach ($this->dropped as [$path, $type, $field]) {
            $w->lose($path, $type, $field);
        }

        return [...$w->losses, ...(new SuppliedLossPaths($this->removed))->losses($entries)];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null Null when nothing changed.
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

    private function changed(Node $node, string $path): ?Node
    {
        $type = $this->nodeRead->kind($node);
        if ($type === NodeType::Caption) {
            return $this->caption($node, $path);
        }
        if ($type === null || !$this->nodeRead->holdsInlines($type)) {
            return $this->fields($node, $path);
        }
        if ($type === NodeType::DefinitionTerm) {
            return $this->leadsTerm($node) ? $this->paragraph($node, $path) : null;
        }
        if ($type !== NodeType::Paragraph) {
            return null;
        }
        $caption = $this->nodeRead->node($node, 'caption');
        $changed = $caption !== null ? $this->caption($caption, $path . '/caption') : null;
        $written = $this->leadsParagraph($node) ? $this->paragraph($node, $path) : null;

        return $changed === null ? $written : $this->nodeRead->with($written ?? $node, ['caption' => $changed]);
    }

    /**
     * Whether a soft break stands in front of the content of a paragraph. A text that opens with a blank, or an
     * empty one in front, keeps the line of the break, unless that would cut off an attribute line.
     */
    public function leadsParagraph(Node $paragraph): bool
    {
        $inlines = $this->nodeRead->childList($paragraph);
        [$breaks, $hasContent] = $this->leading($inlines);
        if (!$hasContent || $breaks === []) {
            return false;
        }
        $first = $inlines[count($breaks)] ?? null;
        $keepsLine = $breaks !== array_keys($breaks)
            || ($first instanceof Text && ($first->value === '' || strspn($first->value, " \t") > 0));

        return !$keepsLine || BraceBlock::of($paragraph, [], $this->nodeRead) !== '';
    }

    /**
     * Whether a soft break stands in front of the content of a term, which starts on the line of its marker. No-break
     * spaces alone have no spelling there (C2-W-022), so they are no content. An earlier pass may have put them in a text.
     */
    public function leadsTerm(Node $term): bool
    {
        $inlines = $this->nodeRead->childList($term);
        $breaks = $this->leading($inlines)[0];
        foreach ($breaks === [] ? [] : $inlines as $inline) {
            $text = $inline instanceof Text ? str_replace("\u{A0}", '', $inline->value) : null;
            if ($text !== '' && !$this->nodeRead->isAny($inline, [NodeType::SoftBreak, NodeType::NonBreakingSpace])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a soft break stands in front of the content of a caption of one block.
     */
    public function leadsCaption(Node $caption): bool
    {
        return $this->leading($this->nodeRead->childList($this->nodeRead->childList($caption)[0] ?? null))[0] !== [];
    }

    /**
     * The fields in the attribute line of a paragraph with nothing but soft breaks, which no content holds.
     *
     * @return array<string>
     */
    public function orphanedFields(Node $paragraph): array
    {
        return BraceBlock::of($paragraph, [], $this->nodeRead) === ''
            || $this->leading($this->nodeRead->childList($paragraph))[1] ? []
            : array_filter(self::LINE_FIELDS, fn (string $field): bool => $this->nodeRead->has($paragraph, $field));
    }

    /**
     * The indexes of the soft breaks in front of the content, and whether there is content behind them. An empty text
     * has no source, so it is none.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $inlines
     *
     * @return array{array<int>, bool}
     */
    private function leading(array $inlines): array
    {
        $breaks = [];
        foreach ($inlines as $at => $inline) {
            if ($this->nodeRead->is($inline, NodeType::SoftBreak)) {
                $breaks[] = $at;
            } elseif (!$this->nodeRead->is($inline, NodeType::Text) || $this->nodeRead->string($inline, 'value') !== '') {
                return [$breaks, true];
            }
        }

        return [$breaks, false];
    }

    /**
     * A paragraph or a term without the soft breaks that lead it.
     */
    private function paragraph(Node $paragraph, string $path): Node
    {
        $inlines = $this->nodeRead->childList($paragraph);
        $breaks = $this->leading($inlines)[0];
        $list = $path . '/children';
        foreach ($breaks as $at) {
            $this->drop($inlines[$at], $list . '/' . $at);
            unset($inlines[$at]);
        }
        $this->removed[$list] = $breaks;

        return $this->nodeRead->withChildren($paragraph, array_values($inlines));
    }

    /**
     * Records the loss of a break and, as `InlineRules4::loseAtomAttributes()` does, of its first field.
     */
    private function drop(Node $break, string $path): void
    {
        $this->dropped[] = [$path, Kinds::name($break), null];
        foreach (['attrs', 'lang', 'dir'] as $field) {
            if ($this->nodeRead->has($break, $field)) {
                $this->dropped[] = [$path, Kinds::name($break), $field];

                return;
            }
        }
    }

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
     * A caption of one paragraph without the soft breaks that lead it; null where none does.
     */
    private function caption(Node $caption, string $path): ?Node
    {
        $blocks = $this->nodeRead->childList($caption);
        $paragraph = count($blocks) === 1 && $this->nodeRead->is($blocks[0], NodeType::Paragraph) ? $blocks[0] : null;
        $inlines = $this->nodeRead->childList($paragraph);
        [$breaks, $hasContent] = $this->leading($inlines);
        if ($paragraph === null || $breaks === []) {
            return null;
        }
        $list = $path . '/children/0/children';
        if (!$hasContent) {
            foreach ($breaks as $at) {
                $this->dropped[] = [$list . '/' . $at, Kinds::name($inlines[$at]), null];
            }

            return $this->nodeRead->withChildren($caption, []);
        }
        foreach ($breaks as $at) {
            $this->drop($inlines[$at], $list . '/' . $at);
            unset($inlines[$at]);
        }
        $this->removed[$list] = $breaks;

        return $this->nodeRead->withChildren(
            $caption,
            [$this->nodeRead->withChildren($paragraph, array_values($inlines))],
        );
    }
}
