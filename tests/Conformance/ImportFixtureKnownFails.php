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
        ],
        'bbcode' => [],
        'djot' => [
            'test-djot-04d05c3e50' => true,
            'test-djot-0e323f5b91' => true,
            'test-djot-0e3f8898e1' => true,
            'test-djot-0e4017d0db' => true,
            'test-djot-0e8419876d' => true,
            'test-djot-1071c7c3fe' => true,
            'test-djot-14d5e09868' => true,
            'test-djot-17e75ef97e' => true,
            'test-djot-1935678312' => true,
            'test-djot-1dbb3ffca7' => true,
            'test-djot-22fb8c0c07' => true,
            'test-djot-2503aaa864' => true,
            'test-djot-252a2d404d' => true,
            'test-djot-2531040ecd' => true,
            'test-djot-2cced43688' => true,
            'test-djot-2e0d5c8204' => true,
            'test-djot-34bbfa2530' => true,
            'test-djot-3a4ebd3ab7' => true,
            'test-djot-3b046e2f0f' => true,
            'test-djot-3b6b9140bd' => true,
            'test-djot-3f62d13dc5' => true,
            'test-djot-3f7d284c02' => true,
            'test-djot-431d94b287' => true,
            'test-djot-453449dea0' => true,
            'test-djot-45817fa0f7' => true,
            'test-djot-4a1228fc07' => true,
            'test-djot-4c8e90347d' => true,
            'test-djot-4d2838b0e3' => true,
            'test-djot-4de74a6a54' => true,
            'test-djot-4e0730152f' => true,
            'test-djot-4ed631c5fa' => true,
            'test-djot-52decc39c3' => true,
            'test-djot-5334772a8f' => true,
            'test-djot-5661bff763' => true,
            'test-djot-5778bd93ad' => true,
            'test-djot-581aa29c23' => true,
            'test-djot-5ac76f12c3' => true,
            'test-djot-5d7bc077ad' => true,
            'test-djot-611235e316' => true,
            'test-djot-67dd116245' => true,
            'test-djot-6b53ddbe14' => true,
            'test-djot-6c1c7c1251' => true,
            'test-djot-6e9de07db4' => true,
            'test-djot-6f361eba6b' => true,
            'test-djot-716686b1f0' => true,
            'test-djot-72fe8e46c0' => true,
            'test-djot-796383861b' => true,
            'test-djot-7f75056827' => true,
            'test-djot-8298a30073' => true,
            'test-djot-843559bc38' => true,
            'test-djot-8cfc70f69b' => true,
            'test-djot-8d51d35e7f' => true,
            'test-djot-8e91c04f3c' => true,
            'test-djot-8f33059ddb' => true,
            'test-djot-8fa638e3a2' => true,
            'test-djot-9037dfbfb6' => true,
            'test-djot-90ebf1924c' => true,
            'test-djot-967ff058e7' => true,
            'test-djot-991b066522' => true,
            'test-djot-9ea8b8b9dd' => true,
            'test-djot-9f8db23c5b' => true,
            'test-djot-a2df3c1935' => true,
            'test-djot-ad84c369a0' => true,
            'test-djot-b8f45bd699' => true,
            'test-djot-b9e2422b24' => true,
            'test-djot-c454c5338d' => true,
            'test-djot-caa03b11de' => true,
            'test-djot-cf095fd273' => true,
            'test-djot-d17e1cc5ad' => true,
            'test-djot-d1c8475616' => true,
            'test-djot-d20c02cafe' => true,
            'test-djot-d5b1e9f68a' => true,
            'test-djot-d690916521' => true,
            'test-djot-d7588ebc23' => true,
            'test-djot-d8551bb7c0' => true,
            'test-djot-e8efdb2a28' => true,
            'test-djot-ee04eab5fe' => true,
            'test-djot-f46c22cf91' => true,
            'test-djot-f9369718a7' => true,
            'test-djot-fb696a0121' => true,
            'ticket-carve-7573' => true,
            'ticket-carve-js-6356-2114437b43' => true,
            'ticket-carve-rs-5390' => true,
        ],
        'gfm' => [],
        'commonmark' => [
            'ticket-carve-rs-5381' => true,
        ],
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
