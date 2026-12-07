<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

/**
 * C2-T-074: the four targets of the table preservation matrix.
 */
enum TableTarget: string
{
    case Html = 'html';
    case Markdown = 'markdown';
    case Plain = 'plain';
    case Ansi = 'ansi';
}
