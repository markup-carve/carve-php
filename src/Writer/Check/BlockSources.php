<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Writer;
use WeakMap;

/**
 * C2-X-023: without its matcher, the source form of a block extension reads back as a core block. The comparison takes that
 * block for the extension (carve-js `sourceCoreEquivalent`).
 *
 * @internal
 */
final readonly class BlockSources
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\Check\Node, string> The fingerprint of the core block of each extension, empty where
     *   its source is refused.
     */
    private WeakMap $cores;

    public function __construct(private WriterState $w)
    {
        $this->cores = new WeakMap();
    }

    public function readBack(Node $expected, Node $actual): bool
    {
        if ($expected->kind !== NodeType::BlockExtension || $actual->kind === NodeType::BlockExtension) {
            return false;
        }
        $core = $this->cores[$expected] ??= $this->core($expected);

        return $core !== '' && $core === $actual->print();
    }

    private function core(Node $extension): string
    {
        $block = $extension->toArray();
        if (!isset($block['source'])) {
            return '';
        }
        unset($block['pos']);
        $written = Writer::writeBlocksWithDiagnostics([$block], ['linkKeys' => $this->w->linkKeys]);
        foreach ($written->diagnostics as $entry) {
            if ($entry->path === '/children/0') {
                return '';
            }
        }
        $compare = $this->w->compare;
        $children = $compare->tree($compare->read($written->source, [], scope: $this->w->foldedScope))['children'] ?? null;
        $core = is_array($children) && count($children) === 1 ? $children[0] : null;

        return is_array($core) ? TreeEquality::fingerprint($core) : '';
    }
}
