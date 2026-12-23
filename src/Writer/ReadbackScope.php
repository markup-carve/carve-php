<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The link keys and abbreviations of a whole document, which a group of its blocks reads back with in place of its
 * own (carve-js `buildSource` with `linkKeys` and `abbreviations`), and how deep in its containers the group stands.
 *
 * @internal
 */
final readonly class ReadbackScope
{
    /**
     * @param array<string, true> $linkKeys
     * @param array<string, string> $abbreviations
     * @param bool $folded Whether the keys and terms are case-folded already.
     * @param int $depth The containers around the group that count toward the depth cap (C2-B-190).
     * @param bool $inCell Whether the group is the content of a table cell, which reads an escaped pipe as a pipe (C2-B-224).
     */
    public function __construct(
        public array $linkKeys,
        public array $abbreviations,
        public bool $folded,
        public int $depth = 0,
        public bool $inCell = false,
    ) {
    }
}
