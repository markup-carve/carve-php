<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

enum SourcePatchStatus: string
{
    case Ready = 'ready';
    case Unresolved = 'unresolved';
}
