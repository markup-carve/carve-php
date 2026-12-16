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

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function text(array $metadata): array
    {
        if ($this->textIds === null || !isset($metadata['data'])) {
            return $metadata;
        }
        $data = Kit::map($metadata['data']);
        $id = Kit::map($data['carve.identity'] ?? null)['id'] ?? null;
        if (is_string($id)) {
            if (isset($this->textIds[$id])) {
                self::removeLegacy($metadata, $data);
            }
            $this->textIds[$id] = true;
        }

        return $metadata;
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
                if (is_string($legacy) && !is_string($node['id'] ?? null)) {
                    $node['id'] = $legacy;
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
