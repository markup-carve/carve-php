<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use stdClass;
use WeakMap;

/**
 * The AST JSON of readonly nodes as the kit carries it in `carve`: what `Kit::decode(Carve::encodeTree())` gives for
 * the node, so keys in canonical order and an empty object as a `stdClass`.
 *
 * @phpstan-import-type CallbackTree from \MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve
 *
 * @internal
 */
final class TreeJson
{
    /**
     * The largest float that `json_decode()` reads back as an integer from a canonical number without a fraction.
     *
     * @var float
     */
    private const INT_BOUND = 9.2e18;

    private ReadonlyInput $input;

    /**
     * The encoded subtrees returned by a typed child helper.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, CallbackTree>
     */
    private WeakMap $converted;

    public function __construct()
    {
        $this->input = new ReadonlyInput(jsonObjects: true);
        $this->converted = new WeakMap();
    }

    /**
     * The node and its subtree, positions included, as a mapping callback reads it.
     *
     * @return array<string, mixed>
     */
    public function node(Node|BlockContent|InlineContent $node): array
    {
        if (isset($this->converted[$node])) {
            return Kit::map($this->converted[$node]);
        }
        $out = Kit::map($this->normalized($this->input->fields($node)));
        $children = get_object_vars($node)['children'] ?? null;
        if (is_array($children)) {
            $out['children'] = [];
            foreach ($children as $child) {
                $out['children'][] = $child instanceof Node
                    ? $this->node($child) : $this->normalized($this->input->value($child));
            }
        }
        TreeEncoder::sortKeys($out);

        return Kit::map($out);
    }

    /**
     * Reuse a helper's already converted subtree when its parent callback returns it.
     *
     * @phpstan-param CallbackTree $encoded
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<array-key, array|bool|float|int|string|null|object> $encoded
     */
    public function remember(Node $node, array $encoded): void
    {
        $this->converted[$node] = $encoded;
    }

    public function forget(Node $node): void
    {
        unset($this->converted[$node]);
    }

    /**
     * The node and its subtree without positions at any depth.
     *
     * @return array<string, mixed>
     */
    public function clean(Node|BlockContent|InlineContent $node): array
    {
        return Kit::map(Kit::clean($this->node($node)));
    }

    /**
     * The fields of the node other than its type, children, positions and the names in `$omit`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<string> $omit
     *
     * @return array<string, mixed>
     */
    public function fields(Node|BlockContent|InlineContent $node, array $omit = []): array
    {
        return Kit::fields(Kit::map($this->normalized($this->input->fields($node))), $omit);
    }

    /**
     * A value of the encoder as JSON text of it decodes: objects as arrays with sorted keys, an empty one as a
     * `stdClass`, and an integral float as the integer the canonical spelling reads back as.
     */
    private function normalized(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $members = get_object_vars($value);

            return $members === [] ? $value : $this->sorted($members);
        }
        if (is_float($value)) {
            return floor($value) === $value && abs($value) < self::INT_BOUND ? (int)$value : $value;
        }
        if (!is_array($value)) {
            return $value;
        }

        return array_is_list($value) ? array_map($this->normalized(...), $value) : $this->sorted($value);
    }

    /**
     * @param array<mixed> $members
     *
     * @return array<mixed>
     */
    private function sorted(array $members): array
    {
        $out = array_map($this->normalized(...), $members);
        TreeEncoder::sortKeys($out);

        return $out;
    }
}
