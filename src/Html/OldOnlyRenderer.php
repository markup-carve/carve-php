<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\BoundRenderer;
use MarkupCarve\Carve\Extension\HostServices;
use MarkupCarve\Carve\Extension\NeedsHostServices;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;

/**
 * C2-H-222: a renderer in an old-only region of a diff, whose output writes no `id` or `name` attribute and whose
 * trusted raw HTML is written as text.
 *
 * @internal
 */
final readonly class OldOnlyRenderer implements NeedsHostServices
{
    public function __construct(private NodeRenderer $renderer, private ?HostServices $services = null)
    {
    }

    public function withServices(HostServices $services): NodeRenderer
    {
        return new self($this->renderer, $services);
    }

    public function render(Node $node, RenderHost $host): OutputNode
    {
        $renderer = $this->services === null ? $this->renderer : new BoundRenderer($this->renderer, $this->services);

        return $this->strip($renderer->render($node, $host));
    }

    private function strip(OutputNode $node): OutputNode
    {
        if ($node instanceof Element) {
            $attributes = array_values(array_filter(
                $node->attributes,
                static fn (Attribute $a): bool => !in_array(strtolower($a->name), ['id', 'name'], true),
            ));

            return new Element($node->name, $attributes, array_map($this->strip(...), $node->children));
        }
        if ($node instanceof Fragment) {
            return new Fragment(array_map($this->strip(...), $node->children));
        }
        if ($node instanceof Raw && $this->renderer instanceof TrustedRawRenderer) {
            return new Text($node->html);
        }

        return $node;
    }
}
