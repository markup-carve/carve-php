<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The import option whose budget an `ImportLimitError` names.
 */
enum ImportLimitOption: string
{
    case MaxNodes = 'maxNodes';
    case MaxDepth = 'maxDepth';
}
