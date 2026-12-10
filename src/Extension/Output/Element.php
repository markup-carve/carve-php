<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

/**
 * C2-X-083: `<name`, each attribute in order, `>`, the children and `</name>`; a void element has no end tag.
 */
final readonly class Element implements OutputNode
{
    /**
     * @param string $name
     * @param array<\MarkupCarve\Carve\Extension\Output\Attribute> $attributes
     * @param array<\MarkupCarve\Carve\Extension\Output\OutputNode> $children
     */
    public function __construct(public string $name, public array $attributes = [], public array $children = [])
    {
    }
}
