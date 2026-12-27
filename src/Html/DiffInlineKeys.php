<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * The comparison keys of the array-backed render diff. Inside a changed pair each wrapper holds its key, made of the
 * keys of its children: reading its whole content again at each level would cost the square of the nesting.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final readonly class DiffInlineKeys
{
    /**
     * The field that holds the key; `without()` takes it off before a node is rendered.
     *
     * @var string
     */
    public const FIELD = 'diffKey';

    /**
     * The inline nodes whose tags do not depend on their content.
     *
     * @var array<string, true>
     */
    public const WRAPPERS = [
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
        'small_caps' => true,
        'span' => true,
        'link' => true,
    ];

    /**
     * Equal normalized values share this text.
     */
    public function text(mixed $value): string
    {
        if (is_array($value)) {
            // `===` holds for -0.0 and 0.0, their JSON differs.
            array_walk_recursive($value, static function (string|int|float|bool|null &$leaf): void {
                $leaf = $leaf === 0.0 ? 0.0 : $leaf;
            });
        }

        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            DeepJson::DEPTH,
        );
    }

    /**
     * A wrapper with its key, as are the wrappers among its children; any other node as it is.
     *
     * @phpstan-param DiffNode $node
     *
     * @phpstan-return DiffNode
     *
     * @param array<string, Json> $node
     *
     * @return array<string, Json>
     */
    public function with(array $node): array
    {
        if (!isset(self::WRAPPERS[$node['type']], $node['children']) || isset($node[self::FIELD])) {
            return $node;
        }
        $children = [];
        $parts = [];
        $run = null;
        foreach ($node['children'] as $child) {
            $child = $this->with($child);
            $children[] = $child;
            // C2-A-040: adjacent texts compare as one.
            if ($child['type'] === NodeType::Text->value) {
                $run ??= ['value' => ''] + $child;
                $run['value'] .= $child['value'] ?? '';

                continue;
            }
            if ($run !== null) {
                $parts[] = $this->text(TreeEquality::normalize($run));
                $run = null;
            }
            $parts[] = $child[self::FIELD] ?? $this->text(TreeEquality::normalize($child));
        }
        if ($run !== null) {
            $parts[] = $this->text(TreeEquality::normalize($run));
        }
        $alone = $node;
        $alone['children'] = [];
        $node['children'] = $children;
        $node[self::FIELD] = hash('xxh128', $this->text([TreeEquality::normalize($alone), $parts]));

        return $node;
    }

    /**
     * The node as the tree holds it.
     *
     * @phpstan-param DiffNode $node
     *
     * @phpstan-return DiffNode
     *
     * @param array<string, Json> $node
     *
     * @return array<string, Json>
     */
    public function without(array $node): array
    {
        if (!isset($node[self::FIELD])) {
            return $node;
        }
        unset($node[self::FIELD]);
        $node['children'] = array_map($this->without(...), $node['children'] ?? []);

        return $node;
    }
}
