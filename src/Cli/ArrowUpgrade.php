<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;

/**
 * @internal
 */
final class ArrowUpgrade
{
    /**
     * @var list<array{int, int, string}>
     */
    private array $edits = [];

    public function __construct(private readonly string $source)
    {
    }

    public function rewrite(int &$count): string
    {
        $count = 0;
        $source = $this->source;
        if (!str_contains($source, '->') && !str_contains($source, '<-') && !str_contains($source, '=>')) {
            return $source;
        }
        (new ChildListRewriter($this->nodes(...)))->document(Carve::parse($source));
        array_multisort(array_column($this->edits, 0), SORT_ASC, $this->edits);
        $count = count($this->edits);
        foreach (array_reverse($this->edits) as [$start, $end, $replacement]) {
            $source = substr_replace($source, $replacement, $start, $end - $start);
        }

        return $source;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $nodes, ChildSlot $slot): array
    {
        foreach ($nodes as $node) {
            if (
                $node instanceof SmartPunctuation && $node->pos !== null
                && substr($this->source, $node->pos->startOffset, $node->pos->endOffset - $node->pos->startOffset) === '<->'
            ) {
                $this->edits[] = [$node->pos->startOffset, $node->pos->endOffset, '<-->'];
            } elseif ($node instanceof Text && $node->pos !== null) {
                $this->text($node->pos->startOffset, $node->pos->endOffset);
            }
        }

        return $nodes;
    }

    private function text(int $start, int $end): void
    {
        for ($at = $start; $at < $end; $at++) {
            $at += strcspn($this->source, '-<=', $at, $end - $at);
            if ($at >= $end) {
                break;
            }
            $replacement = match (true) {
                substr_compare($this->source, '->', $at, 2) === 0
                    && $at + 2 <= $end && !in_array($this->source[$at - 1] ?? '', ['<', '-'], true) => '-->',
                substr_compare($this->source, '<-', $at, 2) === 0
                    && $at + 2 <= $end && ($this->source[$at + 2] ?? '') !== '-' => '<--',
                substr_compare($this->source, '=>', $at, 2) === 0
                    && $at + 2 <= $end && ($this->source[$at - 1] ?? '') !== '=' => '==>',
                default => null,
            };
            if ($replacement === null || $this->escaped($at)) {
                continue;
            }
            $this->edits[] = [$at, $at + 2, $replacement];
            $at++;
        }
    }

    private function escaped(int $at): bool
    {
        $slashes = 0;
        for ($before = $at - 1; $before >= 0 && $this->source[$before] === '\\'; $before--) {
            $slashes++;
        }

        return $slashes % 2 !== 0;
    }
}
