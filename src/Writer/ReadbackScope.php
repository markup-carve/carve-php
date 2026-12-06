<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The link keys and abbreviations of a whole document, which a group of its blocks reads back with in place of its
 * own (carve-js `buildSource` with `linkKeys` and `abbreviations`).
 *
 * @internal
 */
final readonly class ReadbackScope
{
    /**
     * @param array<string, true> $linkKeys
     * @param array<string, string> $abbreviations
     * @param bool $folded Whether the keys and terms are case-folded already.
     */
    public function __construct(public array $linkKeys, public array $abbreviations, public bool $folded)
    {
    }
}
