<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * Compares what two sources of a tree read as. A shortcut reference without a definition is lost beside a copied citation:
 * the two read as one reference without a target, which renders as its source. There it equals its text.
 *
 * @internal
 */
final readonly class LostShortcuts
{
    /**
     * @var array<string, true> The folded keys of the shortcut references of the tree.
     */
    private array $keys;

    private ReadonlyInput $input;

    public function __construct(Document $tree)
    {
        $keys = [];
        $read = new NodeRead();
        $pending = [$tree];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof Link && $node->refForm === RefForm::Shortcut) {
                $keys[(string)$read->foldedKey($node)] = true;
            }
            foreach ($read->walkedValues($node) as $value) {
                foreach (is_array($value) ? $value : [$value] as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }
        $this->keys = $keys;
        $this->input = new ReadonlyInput(positions: false, nodeIds: false);
    }

    public function isSame(Document $first, Document $second): bool
    {
        return TreeEquality::equal($this->blocks($first), $this->blocks($second));
    }

    /**
     * @return array<int|string, mixed>
     */
    private function blocks(Document $read): array
    {
        return $this->plain((array)($this->input->tree($read)['children'] ?? []));
    }

    /**
     * `$value` with the text of each such reference in its place, and texts side by side joined.
     *
     * @param array<int|string, mixed> $value
     *
     * @return array<int|string, mixed>
     */
    private function plain(array $value): array
    {
        $plain = [];
        foreach ($value as $name => $child) {
            $plain[$name] = is_array($child) ? $this->plain($child) : $child;
        }
        if (!array_is_list($plain)) {
            return $plain;
        }
        $nodes = [];
        foreach ($plain as $node) {
            foreach (is_array($node) ? $this->spelled($node) : [$node] as $part) {
                $last = count($nodes) - 1;
                if ($last >= 0 && $this->isText($part) && $this->isText($nodes[$last])) {
                    $nodes[$last]['value'] .= $part['value'];
                } else {
                    $nodes[] = $part;
                }
            }
        }

        return $nodes;
    }

    /**
     * @param array<int|string, mixed> $node
     *
     * @return array<mixed>
     */
    private function spelled(array $node): array
    {
        $key = $node['key'] ?? null;
        $isLost = ($node['type'] ?? null) === NodeType::Link->value && !isset($node['href']) && is_string($key)
            && isset($this->keys[Chars::fold($key)]);
        if (!$isLost) {
            return [$node];
        }
        $form = $node['refForm'] ?? '';
        $end = $form === 'shortcut' ? ']' : ($form === 'collapsed' ? '][]' : '][' . $key . ']');

        return [$this->text('['), ...(array)($node['children'] ?? []), $this->text($end)];
    }

    /**
     * @return array{type: string, value: string}
     */
    private function text(string $value): array
    {
        return ['type' => NodeType::Text->value, 'value' => $value];
    }

    /**
     * @phpstan-assert-if-true array{type: string, value: string} $node
     */
    private function isText(mixed $node): bool
    {
        return is_array($node) && ($node['type'] ?? null) === NodeType::Text->value && is_string($node['value'] ?? null);
    }
}
