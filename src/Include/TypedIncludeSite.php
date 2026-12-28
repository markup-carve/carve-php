<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Diagnostics\IncludeSite;
use MarkupCarve\Carve\Diagnostics\TypedFindingOrigin;
use MarkupCarve\Carve\Resolve\TypedDefinitions;

/**
 * Where the expander walks: the file whose blocks it reads, how deep in includes, and that file's scope.
 *
 * @internal
 */
final readonly class TypedIncludeSite
{
    /**
     * @param string|null $from The id of the file, null for a top-level document without `includes.file`.
     * @param int $depth
     * @param array<string, true> $ancestors The files that include this one, for the cycle test (C2-N-064).
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindingOrigin $origin
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $scope
     */
    public function __construct(
        public ?string $from,
        public int $depth,
        public array $ancestors,
        public TypedFindingOrigin $origin,
        public TypedDefinitions $scope,
    ) {
    }

    /**
     * The site of a file this one includes.
     *
     * @param string $file
     * @param \MarkupCarve\Carve\Diagnostics\IncludeSite $include The include directive's site.
     * @param string $source The selected text of the file.
     * @param int $delta Where that text starts in the file.
     * @param int $linesAbove The lines of the file above that text.
     */
    public function inner(string $file, IncludeSite $include, string $source, int $delta, int $linesAbove): self
    {
        return new self(
            $file,
            $this->depth + 1,
            $this->ancestors + [$file => true],
            new TypedFindingOrigin($source, $delta, $file, [...$this->origin->includedBy ?? [], $include], $linesAbove),
            $this->scope->inner(),
        );
    }

    /**
     * This site for the blocks that another parse of the same file read.
     */
    public function withOrigin(TypedFindingOrigin $origin): self
    {
        return new self($this->from, $this->depth, $this->ancestors, $origin, $this->scope);
    }
}
