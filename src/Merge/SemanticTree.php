<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use stdClass;

/**
 * The semantic view of an encoded tree for a merge: no geometry, no derived result fields (C2-A-162), and adjacent
 * equal text runs as one (C2-A-040). Node slots come from `node-slots.json`.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class SemanticTree
{
    public function __construct(
        private readonly JsonValue $json = new JsonValue(),
        private readonly bool $foldWraps = false,
        private readonly ?GitWraps $wraps = null,
    ) {
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param bool $node
     * @param array<string> $paths
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function of(
        stdClass|array|string|float|int|bool|null $value,
        bool $node = false,
        array $paths = [],
    ): stdClass|array|string|float|int|bool|null {
        if (is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                $items[] = $this->of($item, $node, $paths);
            }

            if ($node && ($this->foldWraps || $this->wraps !== null)) {
                return $this->foldProse($items);
            }

            return $node ? $this->coalesced($items) : $items;
        }
        if (!$value instanceof stdClass) {
            return $value;
        }
        $type = $node ? ($value->type ?? null) : null;
        $slots = is_string($type) ? ($this->slots()[$type] ?? []) : $paths;
        $copy = [];
        foreach ($this->json->members($value) as $key => $child) {
            $key = (string)$key;
            if (is_string($type) && $this->omitted($key, $type, $value)) {
                continue;
            }
            [$isNode, $nested] = $this->slotPath($slots, $key);
            $copy[$key] = $this->of($child, $isNode, $nested);
        }

        return (object)$copy;
    }

    /**
     * Git ignores a wrap only between compatible text runs. Keep breaks beside structural nodes.
     *
     * @param list<Json> $items
     *
     * @return array<int, Json>
     */
    private function foldProse(array $items): array
    {
        $runs = [];
        $hasWrap = false;
        for ($i = 0, $count = count($items); $i < $count; $i++) {
            $first = $items[$i];
            if (!$first instanceof stdClass || !$this->isText($first)) {
                $hasWrap = $hasWrap || ($first instanceof stdClass && ($first->type ?? null) === NodeType::SoftBreak->value);
                $runs[] = $first;

                continue;
            }
            $pieces = [];
            while ($i + 2 < $count) {
                $break = $items[$i + 1];
                if (
                    !$break instanceof stdClass || ($break->type ?? null) !== NodeType::SoftBreak->value
                    || !$this->joinable($first, $items[$i + 2])
                ) {
                    break;
                }
                $i += 2;
                $pieces[] = $this->textValue($items[$i]);
            }
            if ($pieces !== []) {
                $hasWrap = true;
                $first = clone $first;
                $first->value = $this->textValue($first) . ' ' . implode(' ', $pieces);
            }
            $runs[] = $first;
        }

        $folded = $this->coalesced($runs);
        if ($hasWrap) {
            $this->wraps?->remember($folded, $items);
        }

        return $folded;
    }

    /**
     * Whether a revision keeps every text anchor of a base run whose soft breaks it removed.
     *
     * @param array<int, Json> $base
     * @param array<int, Json> $revision
     *
     * @return array<int, Json>
     */
    public function bridged(array $base, array $revision): array
    {
        $joined = $revision[0] ?? null;
        if (count($revision) !== 1 || count($base) < 3 || count($base) % 2 === 0 || !$this->isText($joined)) {
            return $revision;
        }
        $pieces = [];
        foreach ($base as $at => $item) {
            if ($at % 2 === 1 ? !$this->isBreak($item) : !$this->joinable($joined, $item)) {
                return $revision;
            }
            if ($at % 2 === 0) {
                $pieces[] = $item;
            }
        }
        $value = '';
        foreach ($pieces as $piece) {
            $value .= $this->textValue($piece);
        }

        return ($joined instanceof stdClass ? ($joined->value ?? null) : null) === $value ? $pieces : $revision;
    }

    /**
     * @param array<int, Json> $items
     *
     * @return array<int, Json>
     */
    public function coalesced(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            $last = $result === [] ? null : $result[count($result) - 1];
            if ($last instanceof stdClass && $item instanceof stdClass && $this->joinable($last, $item)) {
                $merged = clone $last;
                $merged->value = $this->textValue($last) . $this->textValue($item);
                $result[count($result) - 1] = $merged;

                continue;
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $last
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $next
     */
    private function joinable(stdClass|array|string|float|int|bool|null $last, stdClass|array|string|float|int|bool|null $next): bool
    {
        if (!$last instanceof stdClass || !$next instanceof stdClass || !$this->isText($last) || !$this->isText($next)) {
            return false;
        }
        $left = $this->json->members($last);
        $right = $this->json->members($next);
        unset($left['value'], $right['value']);
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || !$this->json->equal($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    private function isText(stdClass|array|string|float|int|bool|null $value): bool
    {
        return $value instanceof stdClass && ($value->type ?? null) === 'text';
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    private function isBreak(stdClass|array|string|float|int|bool|null $value): bool
    {
        $type = $value instanceof stdClass ? ($value->type ?? null) : null;

        return $type === 'soft_break' || $type === 'hard_break';
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    private function textValue(stdClass|array|string|float|int|bool|null $value): string
    {
        $text = $value instanceof stdClass ? ($value->value ?? '') : '';

        return is_scalar($text) ? (string)$text : '';
    }

    private function omitted(string $key, string $type, stdClass $node): bool
    {
        if ($key === 'pos' || $key === 'segments' || $key === 'srcByteLength') {
            return true;
        }
        $when = Tables::AST_RESULTS[$type][$key] ?? null;

        return $when === '' || ($when === 'reference use' && property_exists($node, 'key'));
    }

    /**
     * @param array<string> $paths
     * @param string $key
     *
     * @return array{bool, array<string>} Whether the member is a node slot, and the slot paths inside it.
     */
    private function slotPath(array $paths, string $key): array
    {
        $nested = [];
        foreach ($paths as $path) {
            if (str_starts_with($path, $key . '.')) {
                $nested[] = substr($path, strlen($key) + 1);
            } elseif (str_starts_with($path, '*.')) {
                $nested[] = substr($path, 2);
            }
        }

        return [in_array($key, $paths, true) || in_array('*', $paths, true), $nested];
    }

    /**
     * Whether `$type` names a node type of `node-slots.json`.
     */
    public function isNode(string $type): bool
    {
        return isset($this->slots()[$type]);
    }

    /**
     * @return array<string, array<string>>
     */
    private function slots(): array
    {
        return Tables::NODE_SLOT_PATHS;
    }
}
