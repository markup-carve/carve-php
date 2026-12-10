<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use stdClass;
use function is_array;
use function is_string;

/**
 * C2-A-092: the ids of the header cells of a tree, and every `headerIds` entry with its path; a reader refuses an entry
 * that names no header cell.
 *
 * @internal
 */
final class HeaderReferences
{
    /**
     * @var array<string, true>
     */
    private array $headers = [];

    /**
     * @var array<array{0: string, 1: string}>
     */
    private array $references = [];

    public function add(stdClass $node, string $path): void
    {
        if (($node->type ?? null) !== 'table_cell') {
            return;
        }
        $attrs = $node->attrs ?? null;
        $id = $attrs instanceof stdClass ? $attrs->id ?? null : null;
        if (($node->header ?? false) === true && is_string($id)) {
            $this->headers[$id] = true;
        }
        $ids = $node->headerIds ?? null;
        foreach (is_array($ids) ? $ids : [] as $at => $headerId) {
            if (is_string($headerId)) {
                $this->references[] = [$headerId, $path . '/headerIds/' . $at];
            }
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public function check(): void
    {
        foreach ($this->references as [$id, $path]) {
            if (!isset($this->headers[$id])) {
                $quoted = json_encode($id, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                throw new CarveTreeError($path, TreeErrorReason::ReaderCheck, 'no header cell has the id ' . $quoted);
            }
        }
    }
}
