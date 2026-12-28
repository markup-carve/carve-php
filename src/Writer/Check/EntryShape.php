<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\BraceBlock;

/**
 * C2-B-067, C2-W-117: what the lines of the entry of a definition list hold, the marker line first.
 *
 * @internal
 */
final class EntryShape
{
    /**
     * The number of `$nodes` before the soft breaks and the empty texts at their end.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function contentLength(array $nodes): int
    {
        $end = count($nodes);
        while ($end > 0 && $this->writesNoText($nodes[$end - 1])) {
            $end--;
        }

        return $end;
    }

    private function writesNoText(Node $node): bool
    {
        return match ($node->kind) {
            NodeType::Text => $node->value === '',
            NodeType::SoftBreak => true,
            NodeType::SmallCaps => $this->contentLength($node->children()) === 0,
            default => false,
        };
    }

    /**
     * Whether the first of `$nodes` that writes anything is a soft break, so nothing stands before the line ending.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function startsBlank(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node->kind !== NodeType::Text || $node->value !== '') {
                return $node->kind === NodeType::SoftBreak;
            }
        }

        return false;
    }

    /**
     * The parts of `$nodes` between its blank lines: a soft break behind a break is lost, and its line ending ends the block.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return non-empty-list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    public function blankLineParts(array $nodes): array
    {
        $nodes = array_slice($nodes, 0, $this->contentLength($nodes));
        $parts = [];
        $part = [];
        foreach ($nodes as $at => $node) {
            if ($node->kind !== NodeType::SoftBreak || $at === 0 || !$nodes[$at - 1]->isBreak()) {
                $part[] = $node;
            } elseif ($part !== []) {
                $parts[] = $part;
                $part = [];
            }
        }
        $parts[] = $part;

        $written = [];
        foreach ($parts as $lines) {
            $written[] = array_slice($lines, 0, $this->contentLength($lines));
        }

        return $written;
    }

    /**
     * The line comments at the start of `$part`, which are blocks behind a blank line, and what stands behind them.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $part
     *
     * @return array{list<\MarkupCarve\Carve\Writer\Check\Node>, list<\MarkupCarve\Carve\Writer\Check\Node>}
     */
    public function leadingComments(array $part): array
    {
        $comments = [];
        foreach ($part as $at => $node) {
            if ($node->kind === NodeType::Comment && $node->string('form') === 'line') {
                $comments[] = $node;
            } elseif ($node->kind !== NodeType::SoftBreak && !($node->kind === NodeType::Text && $node->value === '')) {
                return [$comments, array_slice($part, $at)];
            }
        }

        return [$comments, []];
    }

    /**
     * The blocks that the writer writes of `$holder`: a paragraph without children and an empty heading are left out.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function writtenBlocks(Node $holder): array
    {
        return array_values(array_filter($holder->children(), fn (Node $block): bool => match ($block->kind) {
            NodeType::Heading => $this->contentLength($block->children()) > 0,
            NodeType::Paragraph => $block->children() !== [],
            default => true,
        }));
    }

    private function braceBlock(Node $node): string
    {
        $read = $node->readonly();

        return $read === null ? '' : BraceBlock::of($read);
    }

    /**
     * Whether nothing stands on the line of the marker of `$entry`, which opens an entry only with content.
     */
    public function isUnformed(Node $entry): bool
    {
        if ($entry->kind === NodeType::DefinitionTerm) {
            return $this->startsBlank($entry->children());
        }
        $first = $this->writtenBlocks($entry)[0] ?? null;

        return $first === null || ($first->kind === NodeType::Paragraph && $this->braceBlock($first) === ''
            && ($this->contentLength($first->children()) === 0 || $this->startsBlank($first->children())));
    }

    /**
     * What `$entry` writes on the line of its marker: quote marks or an attribute block, and the content behind them. Null
     * where that line is no text of a paragraph, or where a quote goes on in the next line, which opens it.
     *
     * @return array{string, list<\MarkupCarve\Carve\Writer\Check\Node>}|null
     */
    public function markerContent(Node $entry): ?array
    {
        if ($entry->kind === NodeType::DefinitionTerm) {
            return ['', $entry->children()];
        }
        $first = $this->writtenBlocks($entry)[0] ?? null;
        if ($first === null) {
            return ['', []];
        }
        $lead = '';
        while ($first->kind === NodeType::BlockQuote && array_key_last($first->children()) === 0 && $this->braceBlock($first) === '') {
            $first = $first->children()[0];
            $lead .= ' >';
        }
        if ($first->kind !== NodeType::Paragraph) {
            return null;
        }
        $block = $this->braceBlock($first);
        $content = $first->children();
        if ($lead !== '') {
            $breaks = array_filter($content, static fn (Node $node): bool => $node->isBreak());

            return $block !== '' || $breaks !== [] ? null : [$lead, $content];
        }

        // The content stands in the line below its attributes.
        return $block === '' ? ['', $content] : [' ' . $block, [Node::view(new SoftBreak(), null), ...$content]];
    }
}
