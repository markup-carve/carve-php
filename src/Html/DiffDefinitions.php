<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * The definitions of one diff tree, indexed once so each fragment carries only those it names.
 *
 * The resolver finds a definition by its key alone and every definition renders nothing in place, so a definition
 * whose key no node of the fragment names cannot change the fragment's HTML.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
final class DiffDefinitions
{
    /**
     * Top-level definition types, and whether a fragment takes them. The view holds no snippet use, so a snippet
     * definition beside a node would only write its template again.
     *
     * @var array<string, bool>
     */
    private const TYPES = [
        'link_reference_definition' => true,
        'footnote' => true,
        'abbreviation_def' => true,
        'citation_definition' => true,
        'snippet_definition' => false,
    ];

    /**
     * The definitions in tree order.
     *
     * @var list<DiffNode>
     */
    private array $definitions = [];

    /**
     * Definition positions by key.
     *
     * @var array<string, array<int>>
     */
    private array $byKey = [];

    /**
     * Keys named inside each definition, by position.
     *
     * @var array<int, array<string, true>>
     */
    private array $inner = [];

    /**
     * Positions of definitions without a key: always kept.
     *
     * @var array<int, true>
     */
    private array $keyless = [];

    /**
     * @phpstan-param DiffNode $doc
     *
     * @param array<string, array|string|int|float|bool|null> $doc
     */
    public function __construct(array $doc)
    {
        foreach ($doc['children'] ?? [] as $child) {
            if (!isset(self::TYPES[$child['type']])) {
                continue;
            }
            $at = count($this->definitions);
            $this->definitions[] = $child;
            $key = $child['key'] ?? $child['name'] ?? null;
            if (is_string($key)) {
                $this->byKey[$key][] = $at;
            } else {
                $this->keyless[$at] = true;
            }
            $this->inner[$at] = $this->keys($child);
        }
    }

    /**
     * All definitions, in tree order.
     *
     * @return list<DiffNode>
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * The definitions a fragment holding this node needs, in tree order: those of every key it names, closed over
     * the keys those definitions name in turn.
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<string, array|string|int|float|bool|null> $node
     *
     * @return list<DiffNode>
     */
    public function for(array $node): array
    {
        if ($this->definitions === []) {
            return [];
        }
        $picked = $this->keyless;
        $seen = [];
        $queue = array_keys($this->keys($node));
        while ($queue !== []) {
            $key = (string)array_pop($queue);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            foreach ($this->byKey[$key] ?? [] as $at) {
                $picked[$at] = true;
                foreach ($this->inner[$at] as $name => $_) {
                    $queue[] = $name;
                }
            }
        }
        ksort($picked);
        $out = [];
        foreach ($picked as $at => $_) {
            // The fragment of a definition holds it already.
            if ($this->definitions[$at] !== $node && self::TYPES[$this->definitions[$at]['type']]) {
                $out[] = $this->definitions[$at];
            }
        }

        return $out;
    }

    /**
     * Every string `key` or `name` field in a subtree (a snippet definition is found by its name); a superset of
     * the references is harmless.
     *
     * @phpstan-param DiffNode $tree
     *
     * @param array<string, array|string|int|float|bool|null> $tree
     *
     * @return array<string, true>
     */
    private function keys(array $tree): array
    {
        $keys = [];
        array_walk_recursive($tree, static function (string|int|float|bool|null $value, string|int $field) use (&$keys): void {
            if (($field === 'key' || $field === 'name') && is_string($value)) {
                $keys[$value] = true;
            }
        });

        return $keys;
    }
}
