<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Option\ImportFormat;

/**
 * Every import that reads HTML needs `ext-dom`, also one that builds the HTML itself.
 *
 * @internal
 */
final class DomRequirement
{
    /**
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     */
    public function check(ImportFormat $format): void
    {
        if (!HtmlParser::available()) {
            throw new ImportInputError(
                $format,
                ImportInputReason::InvalidInput,
                'HTML import requires the PHP DOM extension (ext-dom)',
            );
        }
    }
}
