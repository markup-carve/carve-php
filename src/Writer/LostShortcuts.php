<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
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

    private NodeRead $read;

    public function __construct(Document $tree)
    {
        $keys = [];
        $this->read = new NodeRead();
        $pending = [$tree];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof Link && $node->refForm === RefForm::Shortcut) {
                $keys[(string)$this->read->foldedKey($node)] = true;
            }
            foreach ($this->read->walkedValues($node) as $value) {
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
        $before = $this->nodes($this->read->childList($first));
        $after = $this->nodes($this->read->childList($second));
        if (count($before) !== count($after)) {
            return false;
        }
        foreach ($before as $at => $node) {
            if (!TreeEquality::equal($this->input->subtree($node), $this->input->subtree($after[$at]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * `$nodes` with the text of each such reference in its place, and texts side by side joined.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $nodes): array
    {
        $plain = [];
        $run = '';
        foreach ($nodes as $node) {
            foreach ($this->spelled($this->plain($node)) as $part) {
                if ($part instanceof Text) {
                    $run .= $part->value;

                    continue;
                }
                if ($run !== '') {
                    $plain[] = new Text($run);
                    $run = '';
                }
                $plain[] = $part;
            }
        }
        if ($run !== '') {
            $plain[] = new Text($run);
        }

        return $plain;
    }

    private function plain(Node $node): Node
    {
        $changes = [];
        foreach ($this->read->walkedValues($node) as $field => $value) {
            if ($value instanceof Node) {
                $changes[$field] = $this->plain($value);
            } elseif (is_array($value) && ($value[0] ?? null) instanceof Node) {
                $changes[$field] = $this->nodes(array_filter($value, static fn ($child): bool => $child instanceof Node));
            }
        }

        return $changes === [] ? $node : $this->read->with($node, $changes);
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function spelled(Node $node): array
    {
        $isLost = $node instanceof Link && $node->key !== null && $node->href === null
            && isset($this->keys[Chars::fold($node->key)]);
        if (!$isLost) {
            return [$node];
        }
        $end = match ($node->refForm) {
            RefForm::Shortcut => ']',
            RefForm::Collapsed => '][]',
            default => '][' . $node->key . ']',
        };

        return [new Text('['), ...$this->read->childList($node), new Text($end)];
    }
}
