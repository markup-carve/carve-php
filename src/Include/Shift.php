<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use function is_array;
use function is_int;
use function is_string;

/**
 * Internal engine type.
 *
 * @internal
 */
final class Shift
{
    /**
     * @param \MarkupCarve\Carve\Node $root
     * @param \MarkupCarve\Carve\Diagnostics\Findings $findings
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    public static function apply(Node $root, Findings $findings, ?array $quotes = null): void
    {
        self::sequence($root->children ?? [], 0, $findings, $quotes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param \MarkupCarve\Carve\Diagnostics\Findings $findings
     * @param int $context
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    private static function sequence(array $nodes, int $context, Findings $findings, ?array $quotes): int
    {
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Heading) {
                $context = $node->level() ?? $context;

                continue;
            }
            if ($node->kind === NodeType::IncludeNode && $node->children !== null) {
                $options = is_array($node->f['options'] ?? null) ? $node->f['options'] : [];
                $shift = $options['shift'] ?? null;
                $minimum = is_string($shift) ? self::minimum($node->children) : null;
                $amount = is_int($shift) ? $shift : ($minimum === null ? 0 : $context + 1 - $minimum);
                if ($amount !== 0) {
                    self::change($node->children, $amount, $findings, $quotes);
                }
                $context = self::sequence($node->children ?? [], $context, $findings, $quotes);

                continue;
            }
            if ($node->children !== null) {
                self::sequence($node->children, $context, $findings, $quotes);
            }
        }

        return $context;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private static function minimum(array $nodes): ?int
    {
        $minimum = null;
        $stack = $nodes;
        while ($stack !== []) {
            $node = array_pop($stack);
            $level = $node->level();
            if ($node->kind === NodeType::Heading && $level !== null) {
                $minimum = min($minimum ?? 7, $level);
            }
            foreach ($node->children ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $minimum;
    }

    /**
     * C2-N-048: the clamp is reported at the heading, in the file it stands in (C2-N-053), in document order (C2-N-087).
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $amount
     * @param \MarkupCarve\Carve\Diagnostics\Findings $findings
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    private static function change(array $nodes, int $amount, Findings $findings, ?array $quotes): void
    {
        $stack = array_reverse($nodes);
        while ($stack !== []) {
            $node = array_pop($stack);
            $level = $node->level();
            if ($node->kind === NodeType::Heading && $level !== null) {
                $value = $level + $amount;
                $node->f['level'] = max(1, min(6, $value));
                if ($node->f['level'] !== $value) {
                    $slots = ['text' => PlainText::of($node->children ?? [], quotes: $quotes), 'level' => $node->f['level']];
                    $text = Message::fill('include-heading-clamp', $slots);
                    $findings->add('include-heading-clamp', $node, $node->file, message: $text);
                }
            }
            foreach (array_reverse($node->children ?? []) as $child) {
                $stack[] = $child;
            }
        }
    }
}
