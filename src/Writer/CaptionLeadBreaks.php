<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-B-146, C2-W-117: the caption line needs content, so the soft breaks that lead a caption of one paragraph are left
 * out and reported. A caption left with nothing is written without content, which loses it. Each change is a copy of the
 * nodes on its path, so the tree passed in stays as it is.
 *
 * @internal
 */
final class CaptionLeadBreaks
{
    /**
     * The fields that can hold a caption at some depth, as `FlatSlots` walks them.
     *
     * @var array<string>
     */
    private const FIELDS = ['children', 'caption', 'fallback'];

    /**
     * @var array<array{string, string}> The path and type of each dropped break.
     */
    private array $dropped = [];

    /**
     * @var array<string, array<int>> The indexes of the dropped breaks, by the path of their list.
     */
    private array $removed = [];

    /**
     * The children of the root without the dropped breaks; the caller copies the root with them.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public array $children = [];

    private function __construct(private readonly NodeRead $nodeRead)
    {
    }

    /**
     * The pass over the children of `$tree`, or null where no caption starts with a soft break.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    public static function of(NodeRead $nodeRead, Node $tree): ?self
    {
        $pass = new self($nodeRead);
        $children = $nodeRead->children($tree);
        $children = $children !== null ? $pass->list($children, '/children') : null;
        if ($children === null) {
            return null;
        }
        $pass->children = $children;

        return $pass;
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
        foreach ($this->dropped as [$path, $type]) {
            $w->lose($path, $type, null);
        }
        foreach ($entries as $entry) {
            $path = $entry->path === null ? null : LineEndBlanks::suppliedPath($entry->path, $this->removed);
            $w->losses[] = $path === $entry->path ? $entry
                : new Diagnostic(new RecordCode($entry->code->value), $entry->severity, $entry->channel, $entry->message, $path);
        }

        return $w->losses;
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
        $caption = $type === NodeType::Paragraph ? $this->nodeRead->node($node, 'caption') : null;
        $changed = $caption !== null ? $this->caption($caption, $path . '/caption') : null;

        return $changed === null ? null : $this->nodeRead->with($node, ['caption' => $changed]);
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
        $first = 0;
        while (isset($inlines[$first]) && $this->nodeRead->is($inlines[$first], NodeType::SoftBreak)) {
            $first++;
        }
        if ($paragraph === null || $first === 0) {
            return null;
        }
        $list = $path . '/children/0/children';
        for ($at = 0; $at < $first; $at++) {
            $this->dropped[] = [$list . '/' . $at, Kinds::name($inlines[$at])];
        }
        if ($first === count($inlines)) {
            return $this->nodeRead->withChildren($caption, []);
        }
        $this->removed[$list] = range(0, $first - 1);

        return $this->nodeRead->withChildren(
            $caption,
            [$this->nodeRead->withChildren($paragraph, array_slice($inlines, $first))],
        );
    }
}
