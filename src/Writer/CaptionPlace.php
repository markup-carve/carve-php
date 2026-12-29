<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * A block that can have a caption, with its place in the tree.
 *
 * @internal
 */
final readonly class CaptionPlace
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $host
     * @param string $path The path of the host.
     * @param \MarkupCarve\Carve\Ast\Node\Caption|null $caption
     * @param bool $isBelowLost Whether a lost block that is written as its content stands around the host.
     * @param \MarkupCarve\Carve\Ast\Node|null $holder The written block that holds the host.
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $hardBreaks The attributes of a `hardbreaks` div around the host, in
     *   which each line end is a hard break.
     */
    public function __construct(
        public Node $host,
        public string $path,
        public ?Caption $caption,
        public bool $isBelowLost = false,
        public ?Node $holder = null,
        public ?Attributes $hardBreaks = null,
    ) {
    }
}
