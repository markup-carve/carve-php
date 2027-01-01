<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;

/**
 * C2-W-124: a braced comment whose value holds its closer ends there, and the rest of it reads as text. That is the loss of
 * the comment and of the value of a text behind it, and no loss of a node beside it or around it.
 *
 * @internal
 */
final readonly class StandingBesideComments
{
    /**
     * @var string
     */
    private const VALUE = '/value';

    public function __construct(private NodeRead $read)
    {
    }

    /**
     * The result of `$spelled`, the write of `$tree`, without the reports of other nodes in a block that reads back but for its comments.
     */
    public function settled(Document $tree, ReadWrite $spelled): WriteResult
    {
        $written = $spelled->result;
        $leaves = [];
        $others = [];
        foreach ($written->diagnostics as $index => $entry) {
            $path = (string)$entry->path;
            $at = substr($path, 0, -strlen(self::VALUE));
            if (!str_ends_with($path, self::VALUE) || !$this->isCut($this->read->at($tree, $at))) {
                if ($entry->code->value === 'structure-unspellable') {
                    $others[$index] = $path;
                }

                continue;
            }
            while ($this->read->at($tree, $at) instanceof InlineContent) {
                $at = substr($at, 0, (int)strrpos($at, '/children/'));
            }
            $leaves[$at] = [];
        }
        foreach ($leaves === [] ? [] : $others as $index => $at) {
            while (($at = substr($at, 0, (int)strrpos($at, '/'))) !== '') {
                if (isset($leaves[$at])) {
                    $leaves[$at][$index] = true;

                    break;
                }
            }
        }
        $named = [];
        foreach ($leaves as $leaf => $indexes) {
            if ($indexes !== [] && $this->readsBack($tree, $spelled->source(), (string)$leaf)) {
                $named += $indexes;
            }
        }

        return $named === [] ? $written
            : new WriteResult($written->source, array_values(array_diff_key($written->diagnostics, $named)));
    }

    /**
     * Whether the block at `$path` reads back with its comments cut.
     */
    private function readsBack(Document $tree, Document $source, string $path): bool
    {
        $node = $this->read->at($tree, $path);
        $back = $this->read->at($source, $path);

        // The entries in a ruby stand in no child list, so the comparison would not see them.
        return $node !== null && $back !== null && $this->read->holdsInlines($this->read->kind($node))
            && $this->read->kind($node) === $this->read->kind($back) && $this->form($this->cut($node)) === $this->form($back);
    }

    private function isCut(?Node $node): bool
    {
        return $node instanceof Comment && $node->form === CommentForm::Braced && str_contains($node->value, '%}');
    }

    /**
     * `$node` with what each such comment in it reads as.
     */
    private function cut(Node $node): Node
    {
        $children = [];
        foreach ($this->read->childList($node) as $child) {
            if ($this->isCut($child)) {
                $read = (new ReadbackParse())->tree('x{% ' . $this->read->string($child, 'value') . ' %}', false);
                array_push($children, ...array_slice($this->read->childList($read->children[0] ?? $child), 1));
            } else {
                $children[] = $this->cut($child);
            }
        }

        return $children === [] ? $node : $this->read->withChildren($node, $children);
    }

    /**
     * The content of `$block` with its adjacent texts joined, as the tree of a source has them.
     *
     * @return array<mixed>
     */
    private function form(Node $block): array
    {
        $content = $this->read->withChildren(new Paragraph([]), $this->read->childList($block));
        $document = (new SplitTexts($this->read))->join(new Document([$content]));

        return (new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->subtree($document);
    }
}
