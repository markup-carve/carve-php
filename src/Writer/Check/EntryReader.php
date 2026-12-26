<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-B-067: reads the entries of a definition list as entries while a term has opened it, and as the lines of paragraphs
 * otherwise. Mirrors carve-js `write-check-unopened.ts`.
 *
 * @internal
 */
final class EntryReader
{
    /**
     * @var array<string, true> The blocks that later lines are read into, so what follows them in the list is not known here.
     */
    private const CONTAINERS = ['list' => true, 'block_quote' => true, 'definition_list' => true];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $blocks = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $lost = [];

    /**
     * @var array<int, true> The nodes made here, by id.
     */
    public array $standIns = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>|null The entries of the list that is open.
     */
    private ?array $entries = null;

    private bool $opened = false;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>|null The lines of the paragraph that the next line goes on.
     */
    private ?array $lines = null;

    /**
     * That paragraph where the tree has it.
     */
    private ?Node $owner = null;

    public function __construct(private readonly Node $list, private readonly EntryShape $shape)
    {
    }

    /**
     * Reads one entry. Returns false where what it is read as is not known.
     */
    public function read(Node $entry): bool
    {
        if ($this->entries !== null) {
            return $this->readInList($entry);
        }
        // A block that is a container takes the lines behind it.
        $last = $this->blocks[count($this->blocks) - 1] ?? null;
        if ($this->lines === null && $last !== null && isset(self::CONTAINERS[$last->type])) {
            return false;
        }
        if ($entry->kind === NodeType::Comment) {
            $this->block($entry);

            return true;
        }
        if ($entry->kind === NodeType::DefinitionTerm && $this->lines === null && !$this->shape->isUnformed($entry)) {
            $this->opened = true;
            $this->entries = [];

            return $this->readInList($entry);
        }

        return $this->readAsLine($entry);
    }

    private function readInList(Node $entry): bool
    {
        if ($entry->kind === NodeType::Comment || !$this->shape->isUnformed($entry)) {
            $parts = $entry->kind === NodeType::DefinitionTerm ? $this->shape->blankLineParts($entry->children()) : [];
            $rest = array_values(array_filter(array_slice($parts, 1)));
            $this->entries[] = $rest === [] ? $entry : $this->with($entry, $parts[0]);
            $this->behindTerm($rest);

            return true;
        }
        $above = $this->entries[count($this->entries ?? []) - 1] ?? null;
        if ($above?->kind === NodeType::DefinitionDescription) {
            return $this->readLazily($above, $entry);
        }
        if ($above?->kind !== NodeType::DefinitionTerm && ($above?->kind !== NodeType::Comment || $above->string('form') !== 'line')) {
            return false;
        }
        $this->endList();

        return $this->readAsLine($entry);
    }

    /**
     * C2-B-067: a line comment behind a blank line of a term is an entry of the list, which only text ends.
     *
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Node>> $parts
     */
    private function behindTerm(array $parts): void
    {
        foreach ($parts as $at => $part) {
            [$comments, $lines] = $this->shape->leadingComments($part);
            $this->entries = [...$this->entries ?? [], ...$comments];
            array_push($this->lost, ...$comments);
            if ($lines === []) {
                continue;
            }
            $this->endList();
            $this->paragraph($lines);
            foreach (array_slice($parts, $at + 1) as $below) {
                $this->paragraph($below);
            }

            return;
        }
    }

    /**
     * C2-B-024: a bare marker goes on the paragraph that ends the description `$above`, and the list stays open.
     */
    private function readLazily(Node $above, Node $entry): bool
    {
        $this->loseEntry($entry);
        $read = $this->lazily($this->shape->writtenBlocks($above), $entry);
        if ($read === null) {
            return false;
        }
        $more = $entry->kind === NodeType::DefinitionTerm ? [] : array_slice($this->shape->writtenBlocks($entry), 1);
        $entries = $this->entries ?? [];
        // Without a second holder the list is not copied.
        $this->entries = null;
        array_pop($entries);
        $entries[] = $this->with($above, [...$read, ...$more]);
        $this->entries = $entries;

        return true;
    }

    /**
     * `$blocks` with the marker of `$entry` in the paragraph that ends them, also at the end of quotes. Null without one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $blocks
     * @param \MarkupCarve\Carve\Writer\Check\Node $entry
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null
     */
    private function lazily(array $blocks, Node $entry): ?array
    {
        $last = array_pop($blocks);
        if ($last?->kind === NodeType::BlockQuote) {
            $read = $this->lazily($this->shape->writtenBlocks($last), $entry);

            return $read === null ? null : [...$blocks, $this->with($last, $read)];
        }
        $end = $last?->kind === NodeType::Paragraph ? $this->shape->contentLength($last->children()) : 0;
        if ($last === null || $end === 0) {
            return null;
        }
        $lines = array_slice($last->children(), 0, $end);
        $rest = $this->markerLine($entry, $lines);
        $blocks[] = $this->with($last, $lines);
        foreach (array_filter($rest) as $part) {
            $blocks[] = $this->standIn(Node::of(NodeType::Paragraph, $part));
        }

        return $blocks;
    }

    private function readAsLine(Node $entry): bool
    {
        if ($this->opened) {
            $this->loseEntry($entry);
        }
        if ($this->shape->markerContent($entry) === null) {
            return false;
        }
        $this->owner = null;
        $this->lines ??= [];
        foreach ($this->markerLine($entry, $this->lines) as $part) {
            $this->paragraph($part);
        }
        foreach ($entry->kind === NodeType::DefinitionTerm ? [] : array_slice($this->shape->writtenBlocks($entry), 1) as $block) {
            $this->block($block);
        }

        return true;
    }

    /**
     * The soft breaks at the end of its line are lost too: nothing of them stands in the source.
     */
    private function loseEntry(Node $entry): void
    {
        $this->lost[] = $entry;
        $first = $entry->kind === NodeType::DefinitionTerm ? $entry : $this->shape->writtenBlocks($entry)[0] ?? null;
        if ($first?->kind !== NodeType::DefinitionTerm && $first?->kind !== NodeType::Paragraph) {
            return;
        }
        foreach (array_slice($first->children(), $this->shape->contentLength($first->children())) as $node) {
            if ($node->kind === NodeType::SoftBreak) {
                $this->lost[] = $node;
            }
        }
    }

    /**
     * Adds the marker of `$entry` and the content behind it to `$lines`. Returns the content behind its blank lines.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $entry
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $lines
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private function markerLine(Node $entry, array &$lines): array
    {
        [$lead, $content] = $this->shape->markerContent($entry) ?? ['', []];
        $parts = $this->shape->blankLineParts($content);
        $written = $parts[0];
        // A hard break at the end of the line above is its line ending.
        if ($lines !== [] && $lines[count($lines) - 1]->kind !== NodeType::HardBreak) {
            $lines[] = $this->standIn(Node::view(new SoftBreak(), null));
        }
        $marker = ($entry->kind === NodeType::DefinitionTerm ? '::' : ':') . $lead;
        $lines[] = $this->standIn(Node::text($written === [] || $this->shape->startsBlank($written) ? $marker : $marker . ' '));

        array_push($lines, ...$written);

        return array_slice($parts, 1);
    }

    /**
     * Starts a paragraph of the lines `$part`, which the next entry goes on.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $part
     */
    private function paragraph(array $part): void
    {
        $this->close();
        if ($part !== []) {
            $this->lines = $part;
        }
    }

    private function block(Node $node): void
    {
        $this->close();
        if ($node->kind !== NodeType::Paragraph) {
            $this->blocks[] = $node;
        } elseif ($this->shape->contentLength($node->children()) > 0) {
            $this->lines = array_slice($node->children(), 0, $this->shape->contentLength($node->children()));
            $this->owner = $node;
        }
    }

    private function endList(): void
    {
        $this->blocks[] = $this->with($this->list, $this->entries ?? []);
        $this->entries = null;
    }

    public function close(): void
    {
        if ($this->entries !== null) {
            $this->endList();
        }
        if ($this->lines !== null) {
            $this->blocks[] = $this->owner ?? $this->standIn(Node::of(NodeType::Paragraph, $this->lines));
        }
        $this->lines = null;
        $this->owner = null;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     */
    private function with(Node $node, array $children): Node
    {
        return $this->standIn($node->withChildren($children));
    }

    private function standIn(Node $node): Node
    {
        $this->standIns[spl_object_id($node)] = true;

        return $node;
    }
}
