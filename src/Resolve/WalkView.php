<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Node;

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
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function slotChildren(Node $node): array
    {
        $slots = is_array($node->f['slots'] ?? null) ? $node->f['slots'] : [];
        $name = $node->f['name'] ?? null;
        $order = is_string($name) ? $this->declaredSlots[$name] ?? array_keys($slots) : array_keys($slots);
        $out = [];
        foreach ($order as $slot) {
            $list = $slots[$slot] ?? [];
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $kid) {
                if ($kid instanceof Node) {
                    $kid->slotView = true;
                    $out[] = $kid;
                }
            }
        }

        return $out;
    }
}
