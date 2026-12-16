<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\AstVersion;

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
     * @var array<string, true>|null
     */
    private ?array $textIds = null;

    /**
     * @param array<string, mixed> $document
     */
    public function __construct(array $document)
    {
        foreach (Kit::nodes($document['extensions'] ?? null) as $entry) {
            if (($entry['name'] ?? null) === 'carve.identity' && ($entry['version'] ?? null) === '1') {
                $this->textIds = [];

                break;
            }
        }
    }

    public function version(mixed $declared): mixed
    {
        if ($this->textIds !== null && !AstVersion::isCurrent(Kit::str($declared))) {
            return AstVersion::CURRENT;
        }

        return $declared;
    }

    /**
     * @param array<string, mixed> $node
     * @param string $id
     */
    private function restoreLegacy(array &$node, string $id): void
    {
        if ($this->textIds !== null && ($node['type'] ?? null) === 'text') {
            if (isset($this->textIds[$id])) {
                return;
            }
            $this->textIds[$id] = true;
        }
        if (!is_string($node['id'] ?? null)) {
            $node['id'] = $id;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $data
     */
    private static function removeLegacy(array &$node, array $data): void
    {
        unset($data['carve.identity'], $node['data']);
        if ($data !== []) {
            $node['data'] = $data;
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    public function restore(array &$node): void
    {
        if (isset($node['data'])) {
            $data = Kit::map($node['data']);
            if (array_key_exists('carve.identity', $data)) {
                $legacy = Kit::map($data['carve.identity'])['id'] ?? null;
                if (is_string($legacy)) {
                    $this->restoreLegacy($node, $legacy);
                }
                self::removeLegacy($node, $data);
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
