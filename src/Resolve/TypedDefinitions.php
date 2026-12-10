<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Block\TypedFrameBuilder;

/**
 * The definitions references resolve against: top-level ones, the first of each key (C2-B-085). An expanded include
 * is a scope of its own whose misses fall through to the scope that includes it (C2-N-053, C2-N-055).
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

    private bool $abbreviated = false;

    public function __construct(private ?self $parent = null)
    {
    }

    /**
     * The scope of an include expanded inside this one.
     */
    public function inner(): self
    {
        return new self($this);
    }

    public function addLink(LinkReferenceDefinition $definition): void
    {
        $this->links[$definition->key] ??= $definition;
    }

    public function addAbbreviation(AbbreviationDef $definition): void
    {
        $this->abbreviations[$definition->key] ??= $definition;
        for ($scope = $this; $scope !== null && !$scope->abbreviated; $scope = $scope->parent) {
            $scope->abbreviated = true;
        }
    }

    public function addFootnote(string $key, TypedFrameBuilder $definition): void
    {
        $this->footnotes[$key] ??= $definition;
    }

    /**
     * Whether this scope itself, not one it falls through to, defines the key.
     */
    public function ownsLink(string $key): bool
    {
        return isset($this->links[$key]);
    }

    public function ownsAbbreviation(string $key): bool
    {
        return isset($this->abbreviations[$key]);
    }

    public function ownsFootnote(string $key): bool
    {
        return isset($this->footnotes[$key]);
    }

    public function hasAbbreviations(): bool
    {
        return $this->abbreviated;
    }

    public function link(string $key): ?LinkReferenceDefinition
    {
        return $this->links[$key] ?? $this->parent?->link($key);
    }

    public function abbreviation(string $key): ?AbbreviationDef
    {
        return $this->abbreviations[$key] ?? $this->parent?->abbreviation($key);
    }

    public function footnote(string $key): ?TypedFrameBuilder
    {
        return $this->footnotes[$key] ?? $this->parent?->footnote($key);
    }
}
