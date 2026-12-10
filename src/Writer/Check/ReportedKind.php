<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * One opener kind a parse reported in a leaf block (C2-W-088), as the kind rescue escapes it (carve-js `ReportedKinds`).
 *
 * @internal
 */
final class ReportedKind
{
    public function __construct(public readonly KindBlock $block, public readonly string $key)
    {
    }
}
