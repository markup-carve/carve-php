<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The importer temporarily keeps caption paragraph roles for the writer's loss report.
 *
 * @internal
 */
final class CaptionRoles
{
    public function __construct(private readonly bool $active)
    {
    }

    /**
     * @param array<array-key, array|scalar|null> $node
     */
    public function strip(array &$node): void
    {
        if (!$this->active) {
            return;
        }
        $this->visit($node);
    }

    /**
     * @param array<array-key, array|scalar|null> $node
     */
    private function visit(array &$node): void
    {
        if (isset($node['caption']) && is_array($node['caption'])) {
            $caption = &$node['caption'];
            if (isset($caption['children']) && is_array($caption['children'])) {
                foreach ($caption['children'] as &$child) {
                    if (is_array($child) && ($child['type'] ?? null) === 'paragraph') {
                        unset($child['role']);
                    }
                }
                unset($child);
            }
            $this->visit($caption);
            unset($caption);
        }
        if (isset($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as &$child) {
                if (is_array($child)) {
                    $this->visit($child);
                }
            }
            unset($child);
        }
    }
}
