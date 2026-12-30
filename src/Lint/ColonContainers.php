<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The colon containers open at each bare colon run (C2-B-108, C2-B-109, C2-B-125).
 *
 * @internal
 */
final class ColonContainers
{
    /**
     * @var list<string>
     */
    public const TYPES = ['div', 'directive', 'admonition', 'figure_group', 'line_block'];

    /**
     * A run cannot close a container outside the innermost of these.
     *
     * @var list<string>
     */
    private const OWNERS = ['block_quote', 'list_item', 'footnote', 'definition_description'];

    public function __construct(private readonly Context $context)
    {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Lint\ColonRun> $runs The bare runs outside verbatim text, in source order.
     * @param list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $blocks As `ordered()` gives them.
     */
    public function mark(array $runs, array $blocks): void
    {
        $owners = array_values(array_filter(
            $blocks,
            static fn (BlockBounds|BlockRecord $block): bool => in_array($block->type, self::OWNERS, true),
        ));
        $containers = $this->containers($blocks, $owners);
        $this->markClosed($containers, $blocks);
        usort($containers, static fn (ColonContainer $a, ColonContainer $b): int => $a->start <=> $b->start);
        $this->markOpen($runs, $containers, $owners);
        // carve#6974: the anonymous div a bare run opens has a closer of its own when a later run closed it first.
        $divs = [];
        foreach ($containers as $container) {
            if ($container->kind === 'div') {
                $divs[$container->start] = $container;
            }
        }
        foreach ($runs as $run) {
            $run->ownCloser = isset($divs[$run->start]) && $divs[$run->start]->ownClosed;
        }
    }

    /**
     * The blocks in source order, an outer block before the inner one that starts with it.
     *
     * @param list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $blocks
     *
     * @return list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord>
     */
    public static function ordered(array $blocks): array
    {
        $order = static fn (BlockBounds|BlockRecord $a, BlockBounds|BlockRecord $b): int => ($a->start <=> $b->start)
            ?: (strlen($a->path) <=> strlen($b->path));
        $previous = null;
        foreach ($blocks as $block) {
            if ($previous !== null && $order($previous, $block) > 0) {
                usort($blocks, $order);

                break;
            }
            $previous = $block;
        }

        return $blocks;
    }

    /**
     * @param list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $blocks
     * @param list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $owners
     *
     * @return list<\MarkupCarve\Carve\Lint\ColonContainer>
     */
    private function containers(array $blocks, array $owners): array
    {
        $blocks = array_values(array_filter(
            $blocks,
            static fn (BlockBounds|BlockRecord $block): bool => in_array($block->type, self::TYPES, true),
        ));
        usort($blocks, static fn (BlockBounds|BlockRecord $a, BlockBounds|BlockRecord $b): int => $a->opener_start <=> $b->opener_start);
        $next = 0;
        $open = [];
        $containers = [];
        foreach ($blocks as $block) {
            $width = strspn($block->opener_text ?? '', ':');
            if ($width < 3) {
                continue;
            }
            $start = $block->opener_start;
            $line = $this->context->lineOf($start);
            $containers[] = new ColonContainer(
                width: $width,
                line: $line,
                column: $start - $this->context->lineStarts[$line - 1] + 1,
                kind: match ($block->type) {
                    'admonition' => 'admonition',
                    'figure_group' => 'figure group',
                    'line_block' => 'line block',
                    default => preg_match('/^:{3,}[ \t]+\\\\(?:[ \t]|$)/', $block->opener_text ?? '') ? 'hard-break block' : 'div',
                },
                start: $start,
                end: $block->end,
                owner: self::ownerAt($start, $owners, $next, $open),
                firstLine: $block->line->number ?? 0,
                lastLine: $block->last_line->number ?? 0,
                path: $block->path,
            );
        }

        return $containers;
    }

    /**
     * The path of the innermost owner at an offset; the offsets of one cursor ascend.
     *
     * @param int $at
     * @param list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $owners
     * @param int $next
     * @param array<int, \MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $open
     */
    private static function ownerAt(int $at, array $owners, int &$next, array &$open): string
    {
        while (isset($owners[$next]) && $owners[$next]->start <= $at) {
            $open[] = $owners[$next++];
        }
        $found = '';
        foreach ($open as $i => $block) {
            if ($block->end <= $at) {
                unset($open[$i]);
            } elseif (strlen($block->path) > strlen($found)) {
                $found = $block->path;
            }
        }

        return $found;
    }

    /**
     * A colon container is closed by a bare run of at least its width on a later line of its own
     * that no block inside it covers: a run that closed a child is the child's closer.
     *
     * @param list<\MarkupCarve\Carve\Lint\ColonContainer> $containers
     * @param list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $blocks
     */
    private function markClosed(array $containers, array $blocks): void
    {
        $byPath = [];
        foreach ($containers as $container) {
            $byPath[$container->path] = $container;
        }
        if ($byPath === []) {
            return;
        }
        $next = 0;
        $stack = [];
        foreach ($this->context->lines as $line) {
            if (!str_contains($line->text, ':::')) {
                continue;
            }
            $start = $line->quoteStart();
            $text = rtrim(substr($line->text, $start - $line->start));
            $width = strlen($text);
            if ($width < 3 || strspn($text, ':') !== $width) {
                continue;
            }
            while (isset($blocks[$next]) && $blocks[$next]->start <= $start) {
                $block = $blocks[$next++];
                while ($stack !== [] && $stack[array_key_last($stack)]->end < $block->start) {
                    array_pop($stack);
                }
                $stack[] = $block;
            }
            while ($stack !== [] && $stack[array_key_last($stack)]->end < $start + $width) {
                array_pop($stack);
            }
            $container = $stack === [] ? null : ($byPath[$stack[array_key_last($stack)]->path] ?? null);
            if (
                $container !== null && $line->number > $container->firstLine && $line->number <= $container->lastLine
                && $width >= $container->width
            ) {
                $container->closed = true;
            }
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Lint\ColonRun> $runs
     * @param list<\MarkupCarve\Carve\Lint\ColonContainer> $containers
     * @param list<\MarkupCarve\Carve\Lint\BlockBounds|\MarkupCarve\Carve\Lint\BlockRecord> $owners
     */
    private function markOpen(array $runs, array $containers, array $owners): void
    {
        $nextOwner = 0;
        $openOwners = [];
        $next = 0;
        $open = [];
        foreach ($runs as $run) {
            $owner = self::ownerAt($run->start, $owners, $nextOwner, $openOwners);
            while (isset($containers[$next]) && $containers[$next]->start < $run->start) {
                $open[] = $containers[$next++];
            }
            foreach ($open as $i => $container) {
                if (!$this->reaches($container, $run)) {
                    unset($open[$i]);
                } elseif ($container->owner === $owner) {
                    $run->open[] = $container;
                }
            }
            usort($run->open, static fn (ColonContainer $a, ColonContainer $b): int => $b->start <=> $a->start);
            foreach ($run->open as $container) {
                if ($container->width <= $run->width) {
                    $run->closesContainer = true;
                    $container->ownClosed = true;

                    break;
                }
            }
        }
    }

    /**
     * An unclosed container still reaches a run that only blank lines separate from its end.
     */
    private function reaches(ColonContainer $container, ColonRun $run): bool
    {
        if ($container->closed && $run->line > $container->lastLine) {
            return false;
        }
        if ($container->end >= $run->lineStart - 1) {
            return true;
        }

        $gap = $run->lineStart - $container->end;

        return !$container->closed && strspn($this->context->source, " \t\r\n>", $container->end, $gap) === $gap;
    }
}
