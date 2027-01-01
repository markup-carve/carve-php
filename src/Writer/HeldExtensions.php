<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117: the extensions in a pair or a heading that is left out. The loss of that node names none of them
 * and nothing in their fallbacks.
 *
 * @internal
 */
final readonly class HeldExtensions
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * Loses in `$state` each extension and empty ruby below `$node`, which stands at `$path`, and what a fallback holds.
     */
    public function lose(State $state, Node $node, string $path): void
    {
        foreach ($this->in($node, $path) as $below => $lost) {
            $state->lose($below, $lost->type()->value, null);
        }
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Node> Each extension and empty ruby below `$node` and what a
     *   fallback holds, by path.
     */
    public function in(Node $node, string $path): array
    {
        return $this->below($node, $path, $node instanceof InlineExtension);
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function below(Node $node, string $path, bool $inFallback): array
    {
        $found = [];
        $field = $node instanceof InlineExtension ? 'fallback' : 'children';
        foreach ($this->read->nodes($node, $field) ?? [] as $at => $child) {
            $below = $path . '/' . $field . '/' . $at;
            $isExtension = $child instanceof InlineExtension;
            if ($isExtension || $this->isEmptyRuby($child) || ($inFallback && !$child instanceof Text)) {
                $found[$below] = $child;
            }
            $found += $this->below($child, $below, $isExtension || ($inFallback && $child instanceof SmallCaps));
        }

        return $found;
    }

    /**
     * C2-W-117: a ruby without pairs is a node of its own loss, as it is outside of a pair without content.
     */
    private function isEmptyRuby(Node $node): bool
    {
        return $node instanceof Ruby && $node->pairs === [];
    }
}
