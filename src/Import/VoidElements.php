<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Shared HTML void-element vocabulary for the import paths.
 *
 * @internal
 */
final class VoidElements
{
    /**
     * @var array<string, true>
     */
    public const ALL = [
        'area' => true,
        'base' => true,
        'basefont' => true,
        'bgsound' => true,
        'br' => true,
        'col' => true,
        'embed' => true,
        'frame' => true,
        'hr' => true,
        'img' => true,
        'input' => true,
        'keygen' => true,
        'link' => true,
        'meta' => true,
        'param' => true,
        'source' => true,
        'track' => true,
        'wbr' => true,
    ];

    /**
     * @var list<string>
     */
    public const LIBXML_LEGACY = ['bgsound', 'embed', 'keygen', 'source', 'track', 'wbr'];

}
