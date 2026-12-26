<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * A resolved link, image, footnote reference, abbreviation or cross-reference.
 *
 * @internal
 */
final readonly class FixUse
{
    /**
     * @param string $kind The node type, or `nested link` for a link, an autolink or a cross-reference in a link.
     * @param string $group The label it shares with its definition and with the other uses, or the id it names.
     * @param string|int $at A byte offset of the source, or `file:offset` in an included file, which no fix moves.
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $label Null in an included file, and where it names an id: no fix
     *   changes a label there.
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $whole Null in an included file.
     * @param string|int|null $target Where the definition or the heading starts that it resolves to.
     * @param string|int|null $outer The target of the link around a nested one.
     */
    public function __construct(
        public string $kind,
        public string $group,
        public string|int $at,
        public ?ByteRange $label,
        public ?ByteRange $whole,
        public string|int|null $target,
        public string|int|null $outer = null,
    ) {
    }

    public function id(): string
    {
        return $this->kind . ':' . $this->group;
    }
}
