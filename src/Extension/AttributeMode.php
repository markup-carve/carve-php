<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * Which attributes `RenderHost::attributes()` gives (C2-X-033): `Inline` the authored ones, `Block` those plus the
 * generated `data-source-line` of a positioned node under `sourceLines` (`block: true`), `Bare` only that line
 * (`block: true, bare: true`), for a synthesized element such as a row.
 */
enum AttributeMode
{
    case Inline;
    case Block;
    case Bare;
}
