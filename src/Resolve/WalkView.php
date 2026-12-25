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
        $slots = $node->slots();
        $name = PlainText::str($node->f['name'] ?? '');
        $order = new NumberedSlots($name, PlainText::str($node->f['version'] ?? ''));
        $out = [];
        foreach ($order->order($this->declaredSlots[$name] ?? array_keys($slots)) as $slot) {
            $list = $slots[$slot] ?? [];
            foreach ($list as $kid) {
                $kid->slotView = true;
                $out[] = $kid;
            }
        }

        return $out;
    }
}
