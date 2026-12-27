<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\LeavesOutEmptyMarkers;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadbackPrint;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * C2-B-067, C2-W-117: the forms of the definition lists that the writer lost in part.
 *
 * @internal
 */
final class ReadForms
{
    use LeavesOutEmptyMarkers;

    private readonly EntryShape $shape;

    public function __construct()
    {
        $this->shape = new EntryShape();
    }

    private function of(Node $list): ReadForm
    {
        $entries = array_values(array_filter($list->children(), fn (Node $entry): bool => !$this->isEmptyTerm($entry)));
        if ($this->keepsEntries($entries)) {
            return new ReadForm(null, [], []);
        }
        $reader = new EntryReader($list, $this->shape);
        foreach ($entries as $entry) {
            if (!$reader->read($entry)) {
                // The comparison takes the list as it stands then, which repairs its texts only where none of it is lost.
                return new ReadForm(null, [], []);
            }
        }
        $reader->close();

        return new ReadForm($reader->blocks, $reader->lost, $reader->standIns);
    }

    /**
     * The paths of the nodes that the source of the definition list `$list` at `$path` loses because no entry reads there.
     *
     * @return list<array{string, string}> Each path with the kind of its node.
     */
    public function losses(AstNode $list, string $path): array
    {
        if ($this->holdsPlainEntries($list)) {
            return [];
        }
        $prints = new ReadbackPrint(new ReadonlyInput(), written: true);
        $node = Node::mirrorReadonly($list, $prints, $path);
        $first = null;
        foreach ($node->children() as $entry) {
            if ($entry->kind !== NodeType::Comment && !$this->isEmptyTerm($entry)) {
                $first = $entry;

                break;
            }
        }
        // A description, or a marker with nothing behind it, reads back as a paragraph.
        $term = $first?->kind === NodeType::DefinitionTerm;
        $opened = $term && !$this->shape->isUnformed($first);
        $form = $this->of($node);
        $lost = $opened || ($term && $form->blocks === null) ? [] : [[$path, NodeType::DefinitionList->value]];
        foreach ($form->lost as $entry) {
            $lost[] = [$entry->path, $entry->type];
        }

        return $lost;
    }

    /**
     * Whether a term opens `$list` and each entry starts with text and holds no soft break in a term, as nearly every list
     * does. Such a list loses no entry, which shows without a view of it.
     */
    private function holdsPlainEntries(AstNode $list): bool
    {
        $entries = $list instanceof DefinitionList ? $list->children : [];
        foreach ($entries as $entry) {
            $line = $entry instanceof DefinitionDescription ? $entry->children[0] ?? null : $entry;
            $text = $line instanceof DefinitionTerm || $line instanceof Paragraph ? $line->children[0] ?? null : null;
            if (!$text instanceof Text || $text->value === '') {
                return false;
            }
            foreach ($entry instanceof DefinitionTerm ? $entry->children : [] as $child) {
                if ($child instanceof SoftBreak) {
                    return false;
                }
            }
        }

        return ($entries[0] ?? null) instanceof DefinitionTerm;
    }

    /**
     * C2-B-024: the paragraphs of the definition list `$node` that take the marker of a lost entry below them as a line, by
     * path. The entry has the report.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, bool> $lost The loss paths, true for a lost node.
     *
     * @return array<string, true>
     */
    public function markedParagraphs(AstNode $node, string $path, array $lost): array
    {
        $found = [];
        foreach ($node instanceof DefinitionList ? $node->children : [] as $at => $entry) {
            if ($entry instanceof DefinitionDescription && ($lost[$path . '/children/' . ($at + 1)] ?? false)) {
                $below = $path . '/children/' . $at;
                $block = $entry;
                // The paragraph can end quotes in the description.
                do {
                    $last = count($block->children) - 1;
                    while ($last > 0 && $this->isLeftOut($block->children[$last])) {
                        $last--;
                    }
                    $below .= '/children/' . $last;
                    $block = $block->children[$last] ?? null;
                } while ($block instanceof BlockQuote);
                $found[$below] = true;
            }
        }

        return $found;
    }

    private function isLeftOut(BlockContent $block): bool
    {
        return ($block instanceof Heading || $block instanceof Paragraph)
            && $this->isUnwritten($block, (new NodeRead())->childList($block));
    }

    /**
     * `$blocks` as the parse meets them.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $blocks
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function read(WriterState $w, array $blocks): array
    {
        $read = [];
        foreach ($blocks as $node) {
            $marker = $node->kind === NodeType::Heading || $node->kind === NodeType::DefinitionTerm;
            if ($marker && $w->isLost($node) && $this->shape->contentLength($node->children()) === 0) {
                continue;
            }
            if ($node->kind === NodeType::Table) {
                array_push($read, ...($this->kept($w, $node)->blocks ?? [$node]));

                continue;
            }
            $form = $node->kind === NodeType::DefinitionList ? $this->kept($w, $node)->blocks : null;
            // Before a loss is recorded only a list that stays one list takes its form: the text behind it can still be a block.
            array_push($read, ...($form === null || ($w->lost === [] && count($form) > 1) ? [$node] : $form));
        }

        return $read;
    }

    /**
     * The tables in `$blocks` whose source holds a comment in front of them that the tree has in them.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $blocks
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function splitTables(WriterState $w, array $blocks): array
    {
        return array_values(array_filter(
            $blocks,
            fn (Node $node): bool => $node->kind === NodeType::Table && $this->kept($w, $node)->blocks !== null,
        ));
    }

    /**
     * Kept for all rounds of a writer: a repair settles only where it meets the same nodes again.
     */
    private function kept(WriterState $w, Node $block): ReadForm
    {
        $form = $w->shared->readForms[$block] ?? null;
        if ($form === null) {
            $form = $block->kind === NodeType::Table ? (new SplitTable())->of($block) ?? new ReadForm(null, [], []) : $this->of($block);
            $w->shared->readForms[$block] = $form;
            $w->shared->readStandIns += $form->standIns;
        }

        return $form;
    }

    /**
     * Takes back what the comparison asked of the nodes that stand in for a lost list, which is reported already.
     */
    public function dropStandIns(Check $c): void
    {
        $standIns = $c->w->shared->readStandIns;
        if ($standIns === []) {
            return;
        }
        $isOwn = static fn (Node $node): bool => !isset($standIns[spl_object_id($node)]);
        $losses = [];
        foreach ($c->losses as $loss) {
            if ($isOwn($loss[0])) {
                $losses[] = $loss;
            }
        }
        $c->losses = $losses;
        $c->escapes = array_values(array_filter($c->escapes, static fn (Escape $escape): bool => $isOwn($escape->node)));
        $c->forms = array_values(array_filter($c->forms, $isOwn));
    }

    /**
     * Whether every entry opens in the list and stays whole.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $entries
     */
    private function keepsEntries(array $entries): bool
    {
        $opened = false;
        foreach ($entries as $entry) {
            if ($entry->kind === NodeType::Comment) {
                continue;
            }
            if ((!$opened && $entry->kind !== NodeType::DefinitionTerm) || $this->shape->isUnformed($entry)) {
                return false;
            }
            $opened = true;
            if ($entry->kind !== NodeType::DefinitionTerm) {
                continue;
            }
            $before = null;
            foreach ($entry->children() as $node) {
                if ($node->kind === NodeType::SoftBreak && $before?->isBreak() === true) {
                    return false;
                }
                $before = $node;
            }
        }

        return $opened;
    }

    /**
     * Whether the writer leaves `$entry` out as a term without content.
     */
    private function isEmptyTerm(Node $entry): bool
    {
        return $entry->kind === NodeType::DefinitionTerm && $this->shape->contentLength($entry->children()) === 0;
    }
}
