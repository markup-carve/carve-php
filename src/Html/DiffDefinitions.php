<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;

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
     * Top-level definition types.
     *
     * @var array<string, true>
     */
    private const TYPES = [
        'link_reference_definition' => true,
        'footnote' => true,
        'abbreviation_def' => true,
        'citation_definition' => true,
        'snippet_definition' => true,
    ];

    /**
     * The field of an included block that holds the definitions of its file.
     *
     * @var string
     */
    public const FIELD = 'diffFile';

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
     * @param array<string, array|string|int|float|bool|null> $doc A document or an expanded include.
     * @param self|null $parent The definitions around the include.
     */
    public function __construct(private readonly array $doc, private readonly ?self $parent = null)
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
     * The blocks as the render writes them, those of an expanded include in its place (C2-N-075), each of which holds the
     * definitions of its file.
     *
     * @param list<DiffNode> $blocks Blocks of this file.
     *
     * @return list<DiffNode>
     */
    public function inPlace(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $node) {
            if (self::expands($node)) {
                array_push($out, ...(new self($node, $this))->inPlace($node['children'] ?? []));

                continue;
            }
            if ($this->parent !== null) {
                $node[self::FIELD] ??= $this;
            }
            $out[] = $node;
        }

        return $out;
    }

    /**
     * Whether the render writes something at the place of a block of this type.
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<string, array|string|int|float|bool|null> $node
     */
    public static function writes(array $node): bool
    {
        $children = array_map(static fn (array $child): Node => new Node($child['type']), $node['children'] ?? []);

        return HtmlRenderer::visible(new Node($node['type'], $children));
    }

    public static function expands(mixed $node): bool
    {
        return is_array($node) && ($node['type'] ?? null) === NodeType::IncludeNode->value && isset($node['children']);
    }

    /**
     * The blocks of a document that holds this node and the definitions it needs, each in the include it comes from, so
     * the resolver reads every key in its scope (C2-N-054).
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<string, array|string|int|float|bool|null> $node
     *
     * @return list<DiffNode>
     */
    public function around(array $node): array
    {
        $blocks = [$node, ...$this->for($node)];
        if ($this->parent === null) {
            return $blocks;
        }

        return $this->parent->around(array_replace($this->doc, ['children' => $blocks]));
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
            if ($this->definitions[$at] !== $node) {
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
