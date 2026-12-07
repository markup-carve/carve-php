<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * The operation of a JSON Patch entry (RFC 6902).
 */
enum PatchOp: string
{
    case Add = 'add';
    case Remove = 'remove';
    case Replace = 'replace';
    case Move = 'move';
    case Copy = 'copy';
    case Test = 'test';
}
