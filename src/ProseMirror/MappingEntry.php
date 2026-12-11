<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use Closure;

/**
 * One entry of the ProseMirror mapping: a declared span or div, or callbacks for a custom node.
 */
final class MappingEntry
{
    /**
     * @param \MarkupCarve\Carve\ProseMirror\Placement|null $as Null for a callback entry.
     * @param string $class
     * @param array<string>|null $attributes The attributes a declared entry keeps; null for a callback entry, which reads them all.
     * @param bool $content Whether a declared node has content; without it the node is an atom.
     * @param \Closure|null $toTree
     * @param \Closure|null $fromTree
     * @param bool $carve Whether the host node type has a `carve` attribute, so a top-level node keeps its place.
     * @param bool $marks Whether a mapped inline atom inherits surrounding marks.
     */
    public function __construct(
        public readonly ?Placement $as,
        public readonly string $class = '',
        public readonly ?array $attributes = null,
        public readonly bool $content = false,
        public readonly ?Closure $toTree = null,
        public readonly ?Closure $fromTree = null,
        public readonly bool $carve = false,
        public readonly bool $marks = false,
    ) {
    }

    /**
     * @param \MarkupCarve\Carve\ProseMirror\Placement $as
     * @param string $class
     * @param list<string> $attributes
     * @param bool $marks
     * @param bool $carve
     * @param bool $content
     */
    public static function declared(
        Placement $as,
        string $class,
        array $attributes = [],
        bool $content = false,
        bool $carve = false,
        bool $marks = false,
    ): self {
        return new self($as, $class, $attributes, $content, carve: $carve, marks: $marks);
    }

    public static function custom(
        ?Closure $toTree = null,
        ?Closure $fromTree = null,
        bool $carve = false,
        bool $marks = false,
    ): self {
        return new self(null, toTree: $toTree, fromTree: $fromTree, carve: $carve, marks: $marks);
    }
}
