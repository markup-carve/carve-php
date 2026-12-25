<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\Delimiters;
use MarkupCarve\Carve\Inline\InlineBuilder;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Inline\TokenList;

/**
 * C2-I-118: paired inline events of one paragraph, before the finisher builds its inline tree.
 *
 * @internal
 */
final class Counter
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_EMPHASIS_STRONG_LINK = [NodeType::Emphasis, NodeType::Strong, NodeType::Link];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK = [NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * @param list<string> $lines
     *
     * @return list<array{string, int, int, string|null}>|null
     */
    public static function pairs(array $lines): ?array
    {
        if ($lines === []) {
            return [];
        }
        $source = implode("\n", $lines);
        $spans = [];
        $offset = 0;
        foreach ($lines as $line) {
            $spans[] = $offset;
            $offset += strlen($line);
            $spans[] = $offset;
            $offset++;
        }
        $scanner = new Scanner(new Content($source, $spans), new InlineContext(), 0);
        $tokens = $scanner->scan();
        // These shapes need the scanner's later note or image passes. Keep their tree decision.
        if ($scanner->noteUnclosed || $scanner->altImages?->isUnsettled() === true) {
            return null;
        }
        $items = Delimiters::run($scanner, $tokens, 0);
        $pairs = [];
        if (!self::collect($items, $pairs)) {
            return null;
        }
        usort($pairs, static fn (array $a, array $b): int => $a[1] <=> $b[1] ?: $b[2] <=> $a[2]);

        return $pairs;
    }

    /**
     * @param array<int, array<mixed>> $items
     * @param list<array{string, int, int, string|null}> $pairs
     */
    private static function collect(array $items, array &$pairs): bool
    {
        foreach ($items as $item) {
            if (($item[0] ?? null) === Scanner::TEXT) {
                continue;
            }
            if (
                ($item[0] ?? null) !== Scanner::NODE || !($item[1] ?? null) instanceof InlineBuilder
                || !is_int($item[2] ?? null) || !is_int($item[3] ?? null)
            ) {
                return false;
            }
            $node = $item[1];
            if (in_array($node->type, ['emphasis', 'strong', 'link'], true)) {
                $key = $node->type === 'link' && $node->key !== null ? Chars::fold($node->key) : null;
                $pairs[] = [$node->type, $item[2], $item[3], $key];
            } elseif (!in_array($node->type, ['soft_break', 'hard_break'], true)) {
                return false;
            }
            if (($item[5] ?? null) instanceof TokenList && !self::collect($item[5]->list, $pairs)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{string, int, int, string|null}>|null
     */
    public static function treePairs(Node $paragraph): ?array
    {
        if ($paragraph->kind !== NodeType::Paragraph) {
            return null;
        }
        $pairs = [];
        $pending = $paragraph->children();
        while (($node = array_pop($pending)) !== null) {
            if (in_array($node->kind, self::KINDS_EMPHASIS_STRONG_LINK, true)) {
                if ($node->start === null || $node->end === null) {
                    return null;
                }
                $key = $node->kind === NodeType::Link ? $node->string('key') : null;
                $pairs[] = [$node->type, $node->start, $node->end, $key];
            } elseif ($node->kind === NodeType::Text) {
                if (str_contains($node->value ?? '', "\n")) {
                    return null;
                }
            } elseif (!in_array($node->kind, self::KINDS_SOFT_BREAK_HARD_BREAK, true)) {
                return null;
            }
            foreach ($node->children() as $child) {
                $pending[] = $child;
            }
        }
        usort($pairs, static fn (array $a, array $b): int => $a[1] <=> $b[1] ?: $b[2] <=> $a[2]);

        return $pairs;
    }

    /**
     * Count intended pairs before the writer's tree has been placed at source offsets.
     */
    public static function treePairCount(Node $paragraph): ?int
    {
        if ($paragraph->kind !== NodeType::Paragraph) {
            return null;
        }
        $count = 0;
        $pending = $paragraph->children();
        while (($node = array_pop($pending)) !== null) {
            if (in_array($node->kind, self::KINDS_EMPHASIS_STRONG_LINK, true)) {
                $count++;
            } elseif ($node->kind === NodeType::Text) {
                if (str_contains($node->value ?? '', "\n")) {
                    return null;
                }
            } elseif (!in_array($node->kind, self::KINDS_SOFT_BREAK_HARD_BREAK, true)) {
                return null;
            }
            foreach ($node->children() as $child) {
                $pending[] = $child;
            }
        }

        return $count;
    }

    public static function modeledTree(Node $node): bool
    {
        $fields = match ($node->kind) {
            NodeType::Paragraph, NodeType::Emphasis, NodeType::Strong => ['type', 'pos'],
            NodeType::Link => ['type', 'pos', 'key', 'namespace', 'refForm'],
            NodeType::Text => ['type', 'pos', 'value'],
            NodeType::SoftBreak, NodeType::HardBreak => ['type', 'pos'],
            default => null,
        };
        if ($fields === null || array_diff(array_keys($node->fieldMap()), $fields) !== []) {
            return false;
        }
        foreach ($node->children() as $child) {
            if (!self::modeledTree($child)) {
                return false;
            }
        }

        return true;
    }

    public static function shortcutReferenceForms(Node $node): bool
    {
        if ($node->kind === NodeType::Link && $node->string('refForm') !== 'collapsed') {
            return false;
        }
        foreach ($node->children() as $child) {
            if (!self::shortcutReferenceForms($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A changed key or aligned pair is not an extra construct; the tree comparison decides it.
     *
     * @param list<array{string, int, int, string|null}> $expected
     * @param list<array{string, int, int, string|null}> $actual
     * @param string $source
     *
     * @return list<string>|null
     */
    public static function reportedKinds(array $expected, array $actual, string $source): ?array
    {
        $wanted = 0;
        $kinds = [];
        foreach ($actual as $pair) {
            $next = $expected[$wanted] ?? null;
            if ($next === $pair) {
                $wanted++;

                continue;
            }
            if ($next !== null && $next[1] <= $pair[1]) {
                return null;
            }
            $kind = $source[$pair[1]] ?? null;
            if ($kind === null) {
                return null;
            }
            $kinds[$kind === Marks::LBRACE ? substr($source, $pair[1], 2) : $kind] = true;
        }
        if ($wanted !== count($expected)) {
            return null;
        }
        $result = array_keys($kinds);
        sort($result);

        return $result;
    }
}
