<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * Whether registered extensions leave a document as the core reads it. An inert registration only claims nodes and
 * renders extension nodes: it transforms no document and changes no typography or semantic key. A source in which no
 * matcher name occurs offers no node to a transform (C2-X-005), so its parse is the core parse.
 *
 * @internal
 */
final readonly class ClaimScan
{
    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     * @param bool $transformsRun The caller runs the document transforms itself, so one does not make a registration
     *   active.
     */
    public function __construct(private array $definitions, private bool $transformsRun = false)
    {
    }

    public function inert(): bool
    {
        foreach ($this->definitions as $definition) {
            if (
                ($definition->documentTransform !== null && !$this->transformsRun) || $definition->quotes !== null
                || $definition->apostrophe !== null || $definition->semanticKeys !== null
            ) {
                return false;
            }
        }

        return true;
    }

    public function unclaimed(string $source): bool
    {
        if (!$this->inert()) {
            return false;
        }
        foreach ($this->definitions as $definition) {
            $name = $definition->matcher['name'] ?? null;
            if ($name !== null && str_contains($source, $name)) {
                return false;
            }
        }

        return true;
    }
}
