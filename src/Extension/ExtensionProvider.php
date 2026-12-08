<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * A package that ships extensions implements this
 * and is passed in the `extensions` option beside plain `ExtensionDefinition` objects.
 */
interface ExtensionProvider
{
    /**
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    public function definitions(): array;
}
