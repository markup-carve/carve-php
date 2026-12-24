<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\DivNames;
use MarkupCarve\Carve\Writer\NodeRead;
use WeakMap;

/**
 * C2-W-039, C2-W-081 in a source record: a hard-break div whose first class a matcher would claim, but whose opener does
 * not have that name, keeps the hard-break opener. With the name on its opener the record would claim the div.
 *
 * @internal
 */
final readonly class UnclaimedOpeners
{
    private DivNames $names;

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node\Div, string>|null $sourceNames The names on the openers of readonly divs.
     */
    public function __construct(array $definitions, private ?WeakMap $sourceNames = null)
    {
        $this->names = new DivNames($definitions);
    }

    /**
     * The layout to write `$blocks` with, null where no div needs a fact.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node> $blocks
     */
    public function layout(array $blocks): ?Layout
    {
        $read = new NodeRead();
        $facts = [];
        $pending = [[$blocks, '/children/']];
        while (($entry = array_pop($pending)) !== null) {
            [$nodes, $path] = $entry;
            foreach (array_values($nodes) as $at => $node) {
                if ($this->isUnclaimed($node)) {
                    $facts[] = new LayoutNode($path . $at, hardBreakOpener: true);
                }
                $children = match (true) {
                    $node instanceof AstNode => $read->childList($node),
                    $node instanceof Node => $node->children ?? [],
                    default => [],
                };
                if ($children !== []) {
                    $pending[] = [$children, $path . $at . '/children/'];
                }
            }
        }

        return $facts === [] ? null : new Layout($facts);
    }

    private function isUnclaimed(BlockContent|AstNode|Node $node): bool
    {
        if ($node instanceof Div) {
            $classes = $node->attributes()->classes ?? [];
            $name = $this->sourceNames[$node] ?? null;
        } elseif ($node instanceof Node && $node->kind === NodeType::Div) {
            $classes = $node->attrs()->classes ?? [];
            $name = $node->sourceName;
        } else {
            return false;
        }

        return count($classes) > 1 && end($classes) === 'hardbreaks' && $classes[0] !== $name
            && $this->names->isClaimed($classes[0]);
    }
}
