<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

enum MergeStatus: string
{
    case Merged = 'merged';
    case Conflicted = 'conflicted';
}
