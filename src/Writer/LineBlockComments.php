<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-059, C2-B-135: in a line of a line block `%%` is text, so a line comment has no spelling there and leaves the tree
 * before the write. Only the comments that end a line with other content in a container stay, which `BlocksRules5` keeps as
 * lazy lines (C2-B-024).
 *
 * @internal
 */
final class LineBlockComments
{
    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> The loss of each comment by path, null for blanks
     *   between two lazy lines, which are none.
     */
    private array $found = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> The loss of each node that leaves the tree, by path.
     */
    public function in(Document $tree): array
    {
        $this->found = [];
        $this->blocks($tree, '', false);

        return $this->found;
    }

    private function blocks(Node $node, string $path, bool $inContainer): void
    {
        // A line without the prefix of such a container is not its line.
        $inContainer = $inContainer || $node instanceof BlockQuote || $node instanceof ListItem
            || $node instanceof DefinitionDescription || $node instanceof Footnote;
        foreach ($this->writtenLists($node) as $field => $nodes) {
            if ($node instanceof Line) {
                $this->inlines($nodes, $path . '/' . $field, $inContainer && $this->contentEnd($nodes) > 0);
                $this->emptyTexts($nodes, $path . '/' . $field);

                continue;
            }
            foreach ($nodes as $at => $child) {
                $this->blocks($child, $path . '/' . $field . '/' . $at, $inContainer);
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $lazy Whether the comments at the end of the list stay as lazy lines.
     * @param bool $stays Whether such a comment stands before the list.
     *
     * @return bool Whether such a comment stays.
     */
    private function inlines(array $nodes, string $path, bool $lazy, bool $stays = false): bool
    {
        $end = $lazy ? $this->contentEnd($nodes) : count($nodes);
        foreach ($nodes as $at => $node) {
            $below = $path . '/' . $at;
            if ($this->read->isLineComment($node)) {
                $stays = $stays || $at >= $end;
                if ($at < $end) {
                    $this->found[$below] = $this->loss($below);
                }
            } elseif ($stays && $this->isBlank($node)) {
                $this->found[$below] = null;
            } else {
                $isLast = $lazy && $at >= $end - 1 && $this->isUnmarked($node);
                foreach ($this->writtenLists($node) as $field => $inner) {
                    $stays = $this->inlines($inner, $below . '/' . $field, $isLast, $isLast && $stays) || $stays;
                }
            }
        }

        return $stays;
    }

    /**
     * C2-A-175: whether `$node` is written as its content alone, so a comment at its end ends the line.
     */
    private function isUnmarked(Node $node): bool
    {
        return $node instanceof SmallCaps || ($node instanceof InlineExtension && !$this->read->spellsExtension($node));
    }

    /**
     * Whether nothing is left to write of `$node` without its comments: a mark or a reference without content (C2-W-116),
     * or an unmarked node of such and of blanks, which end the line.
     */
    private function isNothing(Node $node): bool
    {
        if ($this->read->isLineComment($node) || $node instanceof Text) {
            return !$node instanceof Text || ($node->value === '' && $this->isBlank($node));
        }
        $isUnmarked = $this->isUnmarked($node);
        $isLeft = fn (Node $child): bool => $isUnmarked
            ? !$this->isNothing($child) && !$this->isBlank($child) : !$this->read->isLineComment($child);
        foreach ($this->writtenLists($node) as $nodes) {
            if (array_filter($nodes, $isLeft) !== []) {
                return false;
            }
        }

        return $isUnmarked
            || $this->read->writesNothing($this->read->childList($node) === [] ? $node : $this->read->withChildren($node, []));
    }

    /**
     * Empty texts are no loss of their own where the line holds nothing else but comments.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     */
    private function emptyTexts(array $nodes, string $path): void
    {
        $texts = array_filter($nodes, fn (Node $node): bool => $this->isBlank($node) && $node instanceof Text && $node->value === '');
        $comments = array_filter($nodes, $this->read->isLineComment(...));
        if ($comments !== [] && count($texts) + count($comments) === count($nodes)) {
            foreach (array_keys($texts) as $at) {
                $this->found[$path . '/' . $at] = null;
            }
        }
    }

    /**
     * The lists of `$node` that are written where it stands, by field.
     *
     * @return array<string, array<\MarkupCarve\Carve\Ast\Node>>
     */
    private function writtenLists(Node $node): array
    {
        $extends = $node instanceof InlineExtension || $node instanceof BlockExtension;
        // C2-W-012: a caption and a cell hold the text of a block, not the block. A source stands for the whole extension,
        // and a citation group is written as its text.
        if ($node instanceof Table || $node instanceof CitationGroup || ($extends && $node->source !== null)) {
            return [];
        }
        $lists = [];
        foreach ($this->read->fieldValues($node) as $field => $value) {
            if (is_array($value)) {
                $lists[$field] = array_filter($value, static fn ($child): bool => $child instanceof Node);
            }
        }
        unset($lists['extensions'], $lists['metadata'], $lists['longDescription'], $lists['short'], $lists['slots']);
        // An extension without a source is written as its fallback, one with brackets as its children.
        if ($node instanceof InlineExtension && $this->read->spellsExtension($node)) {
            unset($lists['fallback']);
        } elseif ($node instanceof IncludeNode || isset($lists['fallback'])) {
            unset($lists['children']);
        }

        return $lists;
    }

    /**
     * Where the comments, the blanks and the nodes without a source that end `$nodes` start.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function contentEnd(array $nodes): int
    {
        $end = count($nodes);
        while ($end > 0 && ($this->isBlank($nodes[$end - 1]) || $this->isNothing($nodes[$end - 1]))) {
            $end--;
        }

        return $end;
    }

    /**
     * Whether `$node` is a text of blanks alone, which the end of a line drops (C2-W-151).
     */
    private function isBlank(Node $node): bool
    {
        return $node instanceof Text && trim($node->value, " \t") === ''
            && !$this->read->hasAny($node, [...UnhostedFields::TEXT_FIELDS, 'data', 'metadata']);
    }

    private function loss(string $path): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('structure-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell a comment node here',
            $path,
        );
    }
}
