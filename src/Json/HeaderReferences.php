<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use stdClass;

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
        if (($node->header ?? false) === true && is_string($node->attrs->id ?? null)) {
            $this->headers[$node->attrs->id] = true;
        }
        foreach ($node->headerIds ?? [] as $at => $id) {
            $this->references[] = [(string)$id, $path . '/headerIds/' . $at];
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Json\TreeError
     */
    public function check(): void
    {
        foreach ($this->references as [$id, $path]) {
            if (!isset($this->headers[$id])) {
                $quoted = json_encode($id, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                throw new TreeError('no header cell has the id ' . $quoted, $path);
            }
        }
    }
}
