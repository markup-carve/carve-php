<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Generated\Tables;
use stdClass;

/**
 * C2-X-038: the slots that the registered standard extensions require of their nodes.
 *
 * @internal
 */
final class RequiredSlots
{
    /**
     * The version of every row of `data/extensions.json`.
     *
     * @var string
     */
    private const VERSION = '1';

    /**
     * The least items of each required slot, by extension name.
     *
     * @var array<string, array<string, int>>
     */
    private array $slots = [];

    /**
     * A host registration under a standard name answers for the slots it declares only.
     */
    public function register(ExtensionDefinition $extension): void
    {
        if ($extension->version === self::VERSION) {
            $this->slots[$extension->name] = array_intersect_key(
                Tables::EXTENSION_REQUIRED_SLOTS[$extension->name] ?? [],
                array_flip($extension->slots),
            );
        }
    }

    /**
     * C2-X-046: a missing slot is refused at the node, whether `slots` is absent or only lacks that slot.
     *
     * @param \stdClass $node
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public function check(stdClass $node, string $path): void
    {
        $name = $node->name ?? null;
        if (!is_string($name) || ($node->version ?? null) !== self::VERSION) {
            // C2-X-004: another version is an unknown extension, which its fallback stands for.
            return;
        }
        foreach ($this->slots[$name] ?? [] as $slot => $least) {
            $items = $node->slots->{$slot} ?? null;
            if (!is_array($items)) {
                throw new CarveTreeError($path, TreeErrorReason::InvalidExtension, 'extension-slot-missing');
            }
            if (count($items) < $least) {
                throw new CarveTreeError($path . '/slots/' . $slot, TreeErrorReason::InvalidExtension, 'extension-slot-items');
            }
        }
    }
}
