<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

/**
 * One edit of an editor session: replace the bytes `from` to `to` of the previous snapshot's source with `insert`.
 */
final readonly class EditorChange
{
    public function __construct(
        public int $from,
        public int $to,
        public string $insert,
    ) {
    }
}
