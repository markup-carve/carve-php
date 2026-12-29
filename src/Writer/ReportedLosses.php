<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * Whether the reports of a caption name each loss in it: without the nodes and fields that they name it is what reads back.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class ReportedLosses
{
    /**
     * @var array<string, true> The reported paths, from the caption on.
     */
    private array $lost = [];

    public function __construct(private readonly ReadonlyInput $arrays)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports in the caption.
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node\Caption $read What the caption reads back as.
     */
    public function areAll(array $entries, Caption $caption, string $path, Caption $read): bool
    {
        $paths = array_map(static fn (Diagnostic $entry): string => substr((string)$entry->path, strlen($path)), $entries);
        $this->lost = array_fill_keys($paths, true);

        return $this->lost !== []
            && TreeEquality::equal($this->without($this->arrays->subtree($caption), ''), $this->arrays->subtree($read));
    }

    /**
     * @param array<DecodedValue> $node
     * @param string $path
     *
     * @return array<DecodedValue>
     */
    private function without(array $node, string $path): array
    {
        $kept = [];
        foreach ($node as $field => $value) {
            if ($field === 'children' && is_array($value)) {
                $kept[$field] = $this->children($value, $path . '/children/');
            } elseif (!isset($this->lost[$path . '/' . $field])) {
                $kept[$field] = $value;
            }
        }

        return $kept;
    }

    /**
     * @param array<DecodedValue> $children
     * @param string $path
     *
     * @return array<int, DecodedValue>
     */
    private function children(array $children, string $path): array
    {
        $kept = [];
        foreach ($children as $at => $child) {
            if (!isset($this->lost[$path . $at])) {
                $kept[] = is_array($child) ? $this->without($child, $path . $at) : $child;
            }
        }

        return $kept;
    }
}
