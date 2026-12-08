<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportResult;

/**
 * The tree of an import as decoded JSON, for tests that read paths or compare with expected arrays.
 */
final class ImportTree
{
    /**
     * @var int
     */
    private const JSON_DEPTH = 100000;

    /**
     * @return array<string, mixed>
     */
    public static function array(ImportResult $result): array
    {
        $decoded = json_decode(Carve::encodeTree($result->tree), true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
