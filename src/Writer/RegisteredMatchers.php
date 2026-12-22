<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Standard;

/**
 * C2-X-049: only a writer with the matcher of an extension can test its source by the transform.
 *
 * @internal
 */
final readonly class RegisteredMatchers
{
    /**
     * @param array<object|string> $extensions Definitions, providers and catalog names.
     */
    public function __construct(private array $extensions)
    {
    }

    public function has(string $name): bool
    {
        foreach ($this->extensions as $extension) {
            $definitions = match (true) {
                $extension instanceof ExtensionProvider => $extension->definitions(),
                is_string($extension) => Standard::definitions($extension) ?? [],
                default => [$extension],
            };
            foreach ($definitions as $definition) {
                if ($definition instanceof ExtensionDefinition && $definition->name === $name && $definition->matcher !== null) {
                    return true;
                }
            }
        }

        return false;
    }
}
