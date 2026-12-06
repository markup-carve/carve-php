<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Block\TypedFrameBuilder;

/**
 * The definitions references resolve against: top-level ones, the first of each key (C2-B-085).
 *
 * @internal
 */
final class TypedDefinitions
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition>
     */
    private array $links = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\AbbreviationDef>
     */
    private array $abbreviations = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    private array $footnotes = [];

    public function addLink(LinkReferenceDefinition $definition): void
    {
        $this->links[$definition->key] ??= $definition;
    }

    public function addAbbreviation(AbbreviationDef $definition): void
    {
        $this->abbreviations[$definition->key] ??= $definition;
    }

    public function addFootnote(string $key, TypedFrameBuilder $definition): void
    {
        $this->footnotes[$key] ??= $definition;
    }

    public function hasAbbreviations(): bool
    {
        return $this->abbreviations !== [];
    }

    public function link(string $key): ?LinkReferenceDefinition
    {
        return $this->links[$key] ?? null;
    }

    public function abbreviation(string $key): ?AbbreviationDef
    {
        return $this->abbreviations[$key] ?? null;
    }

    public function footnote(string $key): ?TypedFrameBuilder
    {
        return $this->footnotes[$key] ?? null;
    }
}
