<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\RenderProfile;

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
     * Whether the profile refuses a block extension, so its degraded form is walked (C2-X-032).
     */
    private readonly bool $refusesBlocks;

    /**
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered
     * @param \MarkupCarve\Carve\Option\RenderProfile $profile
     */
    public function __construct(private readonly array $rendered, RenderProfile $profile = RenderProfile::Full)
    {
        $this->refusesBlocks = $this->refuses($profile, NodeType::BlockExtension);
    }

    private function refuses(RenderProfile $profile, NodeType $type): bool
    {
        $spec = Tables::PROFILES[$profile->value];

        return isset($spec['allowed_block']) && !in_array($type->value, $spec['allowed_block'], true)
            || in_array($type->value, $spec['denied_block'] ?? [], true);
    }

    /**
     * Whether the walk enters the children and slots of an extension node, which a renderer writes.
     */
    public function renders(Node $node): bool
    {
        if ($this->refusesBlocks && $node->kind === NodeType::BlockExtension) {
            return false;
        }

        return $node->slotView || isset($this->rendered[Walk::key($node)]);
    }

    /**
     * The caption of a refused list table, which its degraded form writes and its fallback does not hold (C2-H-165).
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function degradedCaption(Node $node): array
    {
        return $this->refusesBlocks ? (new ListTableCaption())->of($node) : [];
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
