<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Html\Typed\TypedViewOrigin;

/**
 * The expanded copy of the definition a snippet use names: its nodes, the attributes, language and
 * direction of its wrapper, and its origin in a render view.
 *
 * @internal
 */
final readonly class TypedSnippetCopy
{
    /**
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $children
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Html\Typed\TypedViewOrigin|null $origin
     * @param bool $wrapped Whether a span holds the copy without attributes (C2-H-215, roundtrip carriers).
     * @param int $number The number of the use under `roundtrip`, in the order the engine admits it; 0 otherwise.
     * @param string|null $lang
     * @param \MarkupCarve\Carve\Ast\Enum\Dir|null $dir
     */
    public function __construct(
        public array $children,
        public ?Attributes $attrs,
        public ?TypedViewOrigin $origin,
        public bool $wrapped = false,
        public int $number = 0,
        public ?string $lang = null,
        public ?Dir $dir = null,
    ) {
    }

    /**
     * Whether the definition gives a wrapper nothing to carry.
     */
    public function isBare(): bool
    {
        return $this->attrs === null && $this->lang === null && $this->dir === null;
    }
}
