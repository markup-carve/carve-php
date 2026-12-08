<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-068: the citation style of `carve.cite`; `Numbered` writes `[1]`, `AuthorDate` writes `(Author Year)`.
 */
enum CitationMode: string
{
    case Numbered = 'numbered';
    case AuthorDate = 'author-date';
}
