<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Diagnostics\Channel;

/**
 * C2-A-229: contract 2 node identity in the `carve.identity` data namespace becomes the core `id` field.
 *
 * @internal
 */
final class IdentityMigration
{
    /**
     * @var string
     */
    private const NAME = 'carve.identity';

    /**
     * Opaque values: a host record under these keys is no node, whatever its shape.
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
     * @var array<string, mixed>
     */
    public readonly array $document;

    /**
     * The envelope without the declaration, or null for a bare tree.
     *
     * @var array<string, mixed>|null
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
     * @param array<string, mixed> $document
     * @param array<string, mixed>|null $envelope
     * @param string $base The input path of the document.
     */
    public function __construct(array $document, ?array $envelope, string $base)
    {
        $this->version = $this->declaredVersion($document, $envelope);
        $this->node($document, $base);
        $this->document = $this->withoutDeclaration($document);
        $this->envelope = $envelope === null ? null : $this->withoutDeclaration($envelope);
        $this->losses = $this->found;
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed>|null $envelope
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
     * @phpstan-assert-if-true array<string, mixed> $entry
     */
    private function declares(mixed $entry): bool
    {
        return is_array($entry) && (($entry['name'] ?? null) === self::NAME || ($entry['id'] ?? null) === self::NAME);
    }

    /**
     * @param array<string, mixed> $holder
     *
     * @return array<string, mixed>
     */
    private function withoutDeclaration(array $holder): array
    {
        if (!is_array($holder['extensions'] ?? null)) {
            return $holder;
        }
        $kept = array_values(array_filter($holder['extensions'], fn (mixed $entry): bool => !$this->declares($entry)));
        if ($kept === []) {
            unset($holder['extensions']);
        } else {
            $holder['extensions'] = $kept;
        }

        return $holder;
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     */
    private function node(array &$node, string $path): void
    {
        if (is_array($node['data'] ?? null) && array_key_exists(self::NAME, $node['data'])) {
            $this->moveValue($node, $path);
        }
        foreach ($node as $key => &$value) {
            if (!is_array($value) || isset(self::OPAQUE[$key])) {
                continue;
            }
            if (array_is_list($value)) {
                foreach ($value as $index => &$item) {
                    if (is_array($item)) {
                        $this->node($item, $path . '/' . $key . '/' . $index);
                    }
                }
                unset($item);
            } else {
                $this->node($value, $path . '/' . $key);
            }
        }
        unset($value);
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     */
    private function moveValue(array &$node, string $path): void
    {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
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
    }
}
