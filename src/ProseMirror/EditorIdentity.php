<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class EditorIdentity
{
    /**
     * @var array<string, true>
     */
    private array $seen = [];

    /**
     * @param array<string, mixed> $node
     */
    public function restore(array &$node): void
    {
        if (isset($node['data'])) {
            $data = Kit::map($node['data']);
            if (array_key_exists('carve.identity', $data)) {
                $legacy = Kit::map($data['carve.identity'])['id'] ?? null;
                if (is_string($legacy) && !is_string($node['id'] ?? null)) {
                    $node['id'] = $legacy;
                }
                unset($data['carve.identity'], $node['data']);
                if ($data !== []) {
                    $node['data'] = $data;
                }
            }
        }
        if (($node['type'] ?? null) === 'document' && is_array($node['extensions'] ?? null)) {
            $extensions = array_filter(
                $node['extensions'],
                static fn (mixed $e): bool => (Kit::map($e)['name'] ?? null) !== 'carve.identity',
            );
            unset($node['extensions']);
            if ($extensions !== []) {
                $node['extensions'] = array_values($extensions);
            }
        }
        $id = $node['id'] ?? null;
        if (is_string($id)) {
            if (isset($this->seen[$id])) {
                unset($node['id']);
            }
            $this->seen[$id] = true;
        }
    }
}
