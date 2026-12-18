<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use Generator;
use MarkupCarve\Carve\Ast\NodeType;
use stdClass;

/**
 * Restore base line boundaries only for unique, unchanged prose runs.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class GitLineRuns
{
    /**
     * @var array<string, list<Json>|null>
     */
    private array $runs = [];

    /**
     * @param list<Json> $base
     */
    public function __construct(array $base)
    {
        foreach ($this->segments($base) as $text => $run) {
            if ($text !== null) {
                $this->runs[$text] = array_key_exists($text, $this->runs) ? null : $run;
            }
        }
    }

    /**
     * @param array<array-key, Json> $side
     *
     * @return list<Json>
     */
    public function align(array $side): array
    {
        $result = [];
        foreach ($this->segments(array_values($side)) as $text => $run) {
            foreach ($text === null ? $run : ($this->runs[$text] ?? $run) as $item) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @param list<Json> $items
     *
     * @return \Generator<string|null, list<Json>>
     */
    private function segments(array $items): Generator
    {
        for ($i = 0, $count = count($items); $i < $count;) {
            $start = $i;
            $first = $items[$i++];
            $word = $this->word($first);
            if ($word === null) {
                yield null => [$first];

                continue;
            }
            $words = [$word];
            while ($i + 1 < $count) {
                $break = $items[$i];
                $next = $this->word($items[$i + 1]);
                if (
                    $next === null || !$break instanceof stdClass || ($break->type ?? null) !== NodeType::SoftBreak->value
                    || count((array)$break) !== 1
                ) {
                    break;
                }
                $words[] = $next;
                $i += 2;
            }

            yield implode(' ', $words) => array_slice($items, $start, $i - $start);
        }
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $node
     */
    private function word(stdClass|array|string|float|int|bool|null $node): ?string
    {
        return $node instanceof stdClass && ($node->type ?? null) === NodeType::Text->value
            && count((array)$node) === 2 && is_string($node->value ?? null)
            ? $node->value : null;
    }
}
