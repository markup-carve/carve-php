<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Diagnostics\Channel;
use stdClass;
use function array_key_exists;
use function is_array;
use function is_string;

/**
 * C2-A-229: contract 2 node identity in the `carve.identity` data namespace becomes the core `id` field.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class IdentityMigration
{
    /**
     * @var string
     */
    private const NAME = 'carve.identity';

    /**
     * The fields of a node that hold no nodes, whatever their shape. A record that is no node, such as a metadata field
     * map, names its own keys, so they are not opaque there.
     *
     * @var array<string, true>
     */
    private const OPAQUE = [
        'data' => true,
        'props' => true,
        'attrs' => true,
        'pos' => true,
        'segments' => true,
        'payload' => true,
        'resources' => true,
        'extensions' => true,
    ];

    /**
     * The document with every version 1 identity value moved to its node's `id` and no declaration.
     *
     * @var array<array-key, Json>
     */
    public readonly array $document;

    /**
     * The envelope without the declaration, or null for a bare tree.
     *
     * @var array<array-key, Json>|null
     */
    public readonly ?array $envelope;

    /**
     * The `migration-loss` entries, by input path.
     *
     * @var array<int, array<string, string>>
     */
    public readonly array $losses;

    /**
     * @var array<int, array<string, string>>
     */
    private array $found = [];

    private readonly ?string $version;

    /**
     * @param array<array-key, Json> $document
     * @param array<array-key, Json>|null $envelope
     * @param string $base The input path of the document.
     */
    public function __construct(array $document, ?array $envelope, string $base)
    {
        $this->version = $this->declaredVersion($document, $envelope);
        $this->document = $this->withoutDeclaration($this->node($document, $base));
        $this->envelope = $envelope === null ? null : $this->withoutDeclaration($envelope);
        $this->losses = $this->found;
    }

    /**
     * @param array<array-key, Json> $document
     * @param array<array-key, Json>|null $envelope
     */
    private function declaredVersion(array $document, ?array $envelope): ?string
    {
        foreach ([$document, $envelope ?? []] as $holder) {
            foreach (is_array($holder['extensions'] ?? null) ? $holder['extensions'] : [] as $entry) {
                if ($this->declares($entry)) {
                    return is_string($entry['version'] ?? null) ? $entry['version'] : null;
                }
            }
        }

        return null;
    }

    /**
     * @phpstan-assert-if-true array<array-key, Json> $entry
     *
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $entry
     */
    private function declares(stdClass|array|string|float|int|bool|null $entry): bool
    {
        return is_array($entry) && (($entry['name'] ?? null) === self::NAME || ($entry['id'] ?? null) === self::NAME);
    }

    /**
     * @param array<array-key, Json> $holder
     *
     * @return array<array-key, Json>
     */
    private function withoutDeclaration(array $holder): array
    {
        if (!is_array($holder['extensions'] ?? null)) {
            return $holder;
        }
        $kept = [];
        foreach ($holder['extensions'] as $entry) {
            if (!$this->declares($entry)) {
                $kept[] = $entry;
            }
        }
        if ($kept === []) {
            unset($holder['extensions']);
        } else {
            $holder['extensions'] = $kept;
        }

        return $holder;
    }

    /**
     * The node or record, and every node below it, with its identity value moved.
     *
     * @param array<array-key, Json> $node
     * @param string $path
     *
     * @return array<array-key, Json>
     */
    private function node(array $node, string $path): array
    {
        $isNode = is_string($node['type'] ?? null);
        if ($isNode && is_array($node['data'] ?? null) && array_key_exists(self::NAME, $node['data'])) {
            $node = $this->moveValue($node, $node['data'], $path);
        }
        foreach ($node as $key => $value) {
            if (is_array($value) && !($isNode && isset(self::OPAQUE[$key]))) {
                $node[$key] = $this->members($value, $path . '/' . $key);
            }
        }

        return $node;
    }

    /**
     * A list of nodes, or the record under a node field.
     *
     * @param array<array-key, Json> $value
     * @param string $path
     *
     * @return array<array-key, Json>
     */
    private function members(array $value, string $path): array
    {
        if (!array_is_list($value)) {
            return $this->node($value, $path);
        }
        foreach ($value as $index => $item) {
            if (is_array($item)) {
                $value[$index] = $this->node($item, $path . '/' . $index);
            }
        }

        return $value;
    }

    /**
     * @param array<array-key, Json> $node
     * @param array<array-key, Json> $data
     * @param string $path
     *
     * @return array<array-key, Json>
     */
    private function moveValue(array $node, array $data, string $path): array
    {
        $value = $data[self::NAME] ?? null;
        $id = $this->version === '1' && is_array($value) ? ($value['id'] ?? null) : null;
        unset($data[self::NAME]);
        if (is_string($id) && $id !== '' && !array_key_exists('id', $node)) {
            $node['id'] = $id;
        } else {
            $this->found[] = [
                'code' => 'migration-loss',
                'severity' => 'warning',
                'channel' => Channel::RenderLoss->value,
                'path' => $path . '/data/' . self::NAME,
                'message' => 'contract 3 has no reading for this node identity value',
            ];
        }
        if ($data === []) {
            unset($node['data']);
        } else {
            $node['data'] = $data;
        }

        return $node;
    }
}
