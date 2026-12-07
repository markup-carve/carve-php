<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

use MarkupCarve\Carve\Import\ImportInputError;

/**
 * C2-T-079: a BBCode input past the byte limit, refused before any tree is made.
 */
final class BbcodeInputTooLargeError extends ImportInputError
{
    public function __construct(int $length)
    {
        parent::__construct(
            'BBCode input exceeds maximum length of ' . BbcodeImporter::MAX_INPUT_LENGTH . ' bytes (got ' . $length . ')',
        );
    }
}
