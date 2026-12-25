<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * Whether an inline extension source reads back in a table cell, where its pipes take a backslash (C2-W-098). In a comment
 * such a backslash is part of the value.
 *
 * @internal
 */
final readonly class CellSource
{
    private ReadonlyInput $input;

    public function __construct(private State $state)
    {
        $this->input = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param string $placed The source of the node with the backslashes of a cell.
     * @param string $path
     */
    public function readsBack(InlineExtension $node, string $placed, string $path): bool
    {
        // C2-X-049: the transform can read the attributes.
        $written = $placed . BraceBlock::of($node, ['pipes' => true]);
        $key = serialize([$this->input->subtree($node), $written, 'cell']);
        $result = $this->state->cachedExtensionReadBack($key);
        if ($result === null) {
            $result = $this->check($node, $written, $path);
            if (strlen($key) <= 4096) {
                $this->state->rememberExtensionReadBack($key, $result);
            }
        }

        return $result;
    }

    private function check(InlineExtension $node, string $written, string $path): bool
    {
        $state = $this->state;
        $probe = ExtensionSource::withDefinitions("| $written |\n", $state->labels, $state) . $state->abbreviationLines($written);
        $state->chargeRepair($path, 'extension-cell', $probe);
        $read = $state->compare->unpositioned($probe, $state->extensions === [] ? [] : ['extensions' => $state->extensions]);
        $content = $state->read->childList($state->read->childList($read)[0] ?? null);
        $only = array_shift($content);
        while ($only !== null && $content === [] && !$only instanceof InlineContent) {
            $content = $state->read->childList($only);
            $only = array_shift($content);
        }
        if (!$only instanceof InlineExtension || $content !== []) {
            return false;
        }

        return TreeEquality::equal(
            $this->input->subtree($state->read->without($only, 'attrs', 'source')),
            $this->input->subtree($state->read->without($node, 'attrs', 'source')),
        );
    }
}
