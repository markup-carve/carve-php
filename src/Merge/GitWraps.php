<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use MarkupCarve\Carve\Ast\NodeType;
use stdClass;
use WeakMap;

/**
 * Each nonempty node list in a decoded tree owns its first node. Use that object to track the list
 * across sibling moves without adding metadata to the tree or relying on a path.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class GitWraps
{
    /**
     * @var \WeakMap<\stdClass, list<Json>>
     */
    private readonly WeakMap $originals;

    /**
     * @var \WeakMap<\stdClass, array{ours: array<array-key, Json>, theirs: array<array-key, Json>, result: array<int, Json>|false}>
     */
    private readonly WeakMap $decisions;

    public function __construct()
    {
        $this->originals = new WeakMap();
        $this->decisions = new WeakMap();
    }

    /**
     * @param list<Json> $folded
     * @param list<Json> $original
     */
    public function remember(array $folded, array $original): void
    {
        $first = $folded[0] ?? null;
        if ($first instanceof stdClass) {
            $this->originals[$first] = $original;
        }
    }

    /**
     * @param array<array-key, Json> $items
     *
     * @return list<Json>|null
     */
    public function original(array $items): ?array
    {
        $first = $items[0] ?? null;

        return $first instanceof stdClass ? $this->originals[$first] ?? null : null;
    }

    /**
     * @param array<array-key, Json> $items
     */
    public function hasBoundary(array $items): bool
    {
        if ($this->original($items) !== null) {
            return true;
        }
        foreach ($items as $item) {
            if ($item instanceof stdClass && ($item->type ?? null) === NodeType::HardBreak->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * An outer retry can revisit the same descendants at another index. A prior conflict rules out
     * that retry, while a clean result can be reused verbatim.
     *
     * @param \stdClass $first
     * @param array<array-key, Json> $ours
     * @param array<array-key, Json> $theirs
     *
     * @return array<int, Json>|false|null
     */
    public function decision(stdClass $first, array $ours, array $theirs): array|false|null
    {
        $prior = $this->decisions[$first] ?? null;

        return $prior !== null && $prior['ours'] === $ours && $prior['theirs'] === $theirs ? $prior['result'] : null;
    }

    /**
     * @param \stdClass $first
     * @param array<array-key, Json> $ours
     * @param array<array-key, Json> $theirs
     * @param array<int, Json>|false $result
     */
    public function record(stdClass $first, array $ours, array $theirs, array|false $result): void
    {
        $this->decisions[$first] = compact('ours', 'theirs', 'result');
    }
}
