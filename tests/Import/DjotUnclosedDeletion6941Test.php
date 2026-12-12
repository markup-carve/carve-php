<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotUnclosedDeletion6941Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'reproduction' => ["{---\n", "{-–\n"],
            'surrounding text' => ["a {--- b\n", "a {-– b\n"],
            'four hyphens' => ["{----\n", "{-—\n"],
            'five hyphens' => ["{-----\n", "{-––\n"],
            'closed deletion' => ["{-a-}\n", "{-a-}\n"],
            'attribute after an empty deletion' => ["{--}{.x}\n", "{[-\\-}]{.x}\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testUnclosedDeletionResumesSmartPunctuation(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
