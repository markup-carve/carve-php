<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * The nodes a claim transform may be handed, in a render that otherwise parses without positions: `TypedPositions`
 * writes positions only while a claimable node is open, so a transform reads the positions `Engine` gives it
 * (C2-A-138) without the cost of positions on the whole tree.
 *
 * @internal
 */
final class ClaimScope
{
    /**
     * How many claimable nodes are open around the node being built.
     */
    public int $depth = 0;

    /**
     * @var array<string, true>
     */
    private array $divs = [];

    /**
     * @var array<string, true>
     */
    private array $fences = [];

    /**
     * @var array<string, true>
     */
    private array $leaves = [];

    /**
     * @var array<string, true>
     */
    private array $inlines = [];

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     */
    public function __construct(array $definitions)
    {
        foreach ($definitions as $definition) {
            $name = $definition->matcher['name'] ?? '';
            match ($definition->transform === null ? null : $definition->matcher['form'] ?? null) {
                'div' => $this->divs[$name] = true,
                'fence' => $this->fences[$name] = true,
                'leaf' => $this->leaves[$name] = true,
                'inline' => $this->inlines[$name] = true,
                default => null,
            };
        }
    }

    /**
     * Whether no definition can claim a node, so a parse needs no scope.
     */
    public function empty(): bool
    {
        return $this->divs === [] && $this->fences === [] && $this->leaves === [] && $this->inlines === [];
    }

    /**
     * A div, code fence or leaf extension a transform may claim.
     */
    public function claims(Frame $frame): bool
    {
        return match ($frame->kind) {
            Frame::DIV => isset($this->divs[$frame->nameClass]),
            Frame::CODE => isset($this->fences[$frame->syntax]),
            Frame::LEAF_EXTENSION => isset($this->leaves[$frame->value]),
            default => false,
        };
    }

    public function claimsInline(string $name): bool
    {
        return isset($this->inlines[$name]);
    }
}
