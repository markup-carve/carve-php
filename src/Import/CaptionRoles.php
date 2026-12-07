<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Kinds;

/**
 * The importer temporarily keeps caption paragraph roles for their exact writer loss paths.
 *
 * @phpstan-type ImportNode array<array-key, mixed>
 *
 * @internal
 */
final class CaptionRoles
{
    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $losses = [];

    public function __construct(private readonly bool $active)
    {
    }

    /**
     * @phpstan-param ImportNode $node
     *
     * @param array $node
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function take(array &$node): array
    {
        if ($this->active) {
            $this->visit($node, '');
        }

        return $this->losses;
    }

    /**
     * @phpstan-param ImportNode $node
     *
     * @param array $node
     * @param string $path
     */
    private function visit(array &$node, string $path): void
    {
        if (isset($node['caption']) && is_array($node['caption'])) {
            $caption = &$node['caption'];
            if (isset($caption['children']) && is_array($caption['children'])) {
                foreach ($caption['children'] as $index => &$child) {
                    if (!is_array($child)) {
                        continue;
                    }
                    $childPath = $path . '/caption/children/' . $index;
                    if (Kinds::name($child) === 'paragraph' && !isset($child['caption']) && isset($child['role'])) {
                        $children = $child['children'] ?? null;
                        $imageOnly = is_array($children) && count($children) === 1
                            && Kinds::name($children[0] ?? null) === 'image';
                        if (!$imageOnly) {
                            $this->losses[] = new Diagnostic(
                                'field-unspellable',
                                'warning',
                                'render-loss',
                                'Carve source cannot spell the role field of a paragraph node here',
                                $childPath . '/role',
                            );
                        }
                        unset($child['role']);
                    }
                    $this->visit($child, $childPath);
                }
                unset($child);
            }
            unset($caption);
        }
        if (isset($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as $index => &$child) {
                if (is_array($child)) {
                    $this->visit($child, $path . '/children/' . $index);
                }
            }
            unset($child);
        }
    }
}
