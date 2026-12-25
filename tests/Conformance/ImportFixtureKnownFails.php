<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use Composer\InstalledVersions;

/**
 * Shared import fixtures carve-php fails at the pinned spec commit, per manifest format, taken from a real run.
 * Each list stays a subset of the manifest's `expectedFails.php` and only shrinks.
 */
final class ImportFixtureKnownFails
{
    /**
     * @var array<string, array<string, true>>
     */
    public const BY_FORMAT = [
        'html' => [
            'ticket-carve-7681' => true,
            'ticket-carve-7683' => true,
            // carve#8806: a blank line in a code span is written as spaces.
            'ticket-carve-rs-5354' => true,
        ],
        'bbcode' => [],
        'djot' => [],
        'gfm' => [],
        'commonmark' => [],
    ];

    /**
     * GFM fixtures that only fail below league/commonmark 2.11.2, which reads a one-column table without a pipe.
     *
     * @var array<string, true>
     */
    public const GFM_BELOW_COMMONMARK_2_11_2 = [
        'test-gfm-114dbf74b5' => true,
        'test-gfm-8dfdff64a8' => true,
        'test-gfm-92d48992b6' => true,
        'test-gfm-cbb0415f00' => true,
    ];

    public static function has(string $format, string $id): bool
    {
        return isset(self::BY_FORMAT[$format][$id])
            || (isset(self::GFM_BELOW_COMMONMARK_2_11_2[$id])
                && version_compare((string)InstalledVersions::getVersion('league/commonmark'), '2.11.2', '<'));
    }
}
