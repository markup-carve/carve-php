<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * Whether registered extensions leave a document as the core reads it. No registration changes the parse itself:
 * document transforms run on the render view (C2-X-053), and quote glyphs and semantic keys apply at render
 * (C2-X-066). A source in which no matcher name occurs offers no node to a transform (C2-X-005), so its parse is the
 * core parse. An inert registration also leaves the render alone: it only claims nodes and renders extension nodes.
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
        if ($this->setsQuotes()) {
            return false;
        }
        foreach ($this->definitions as $definition) {
            if (($definition->documentTransform !== null && !$this->transformsRun) || $definition->semanticKeys !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * A registration gives the render its quote glyphs, which a render resolves heading keys with.
     */
    public function setsQuotes(): bool
    {
        foreach ($this->definitions as $definition) {
            if ($definition->quotes !== null || $definition->apostrophe !== null) {
                return true;
            }
        }

        return false;
    }

    public function unclaimed(string $source): bool
    {
        foreach ($this->definitions as $definition) {
            $name = $definition->matcher?->name;
            if ($name !== null && str_contains($source, $name)) {
                return false;
            }
        }

        return true;
    }
}
