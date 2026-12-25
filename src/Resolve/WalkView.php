<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Node;
use function in_array;

/**
 * Renderer selection and declared slot order for one resolution walk.
 *
 * @internal
 */
final class WalkView
{
    /**
     * @var array<string, list<string>>
     */
    private array $declaredSlots = [];

    /**
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered
     */
    public function __construct(public readonly array $rendered)
    {
    }

    public function declare(Node $doc): void
    {
        $this->declaredSlots = [];
        $extensions = $doc->f['extensions'] ?? [];
        if (!is_array($extensions)) {
            return;
        }
        foreach ($extensions as $extension) {
            if (!is_array($extension) || !is_string($extension['name'] ?? null) || !is_array($extension['slots'] ?? null)) {
                continue;
            }
            $slots = [];
            foreach ($extension['slots'] as $slot) {
                if (is_string($slot)) {
                    $slots[] = $slot;
                }
            }
            $this->declaredSlots[$extension['name']] = $slots;
        }
    }

    /**
     * C2-H-087: the caption of a list table is the title of its div, so its notes are numbered before those of the rows.
     *
     * @param array<string> $slots
     * @param mixed $name
     * @param mixed $version
     *
     * @return array<string>
     */
    public static function numberingOrder(array $slots, mixed $name, mixed $version): array
    {
        if ($name !== 'carve.listTable' || $version !== '1' || !in_array('caption', $slots, true)) {
            return $slots;
        }

        return ['caption', ...array_diff($slots, ['caption'])];
    }

    /**
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function slotChildren(Node $node): array
    {
        $slots = $node->slots();
        $name = $node->f['name'] ?? null;
        $order = is_string($name) ? $this->declaredSlots[$name] ?? array_keys($slots) : array_keys($slots);
        $version = $node->f['version'] ?? null;
        $out = [];
        foreach (self::numberingOrder($order, $name, $version) as $slot) {
            $list = $slots[$slot] ?? [];
            foreach ($list as $kid) {
                $kid->slotView = true;
                $out[] = $kid;
            }
        }

        return $out;
    }
}
