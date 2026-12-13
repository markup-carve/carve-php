<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageAltFence8189Test extends TestCase
{
    /** @return array<string, array{string}> */
    public static function markers(): array
    {
        return ['div' => [':::'], 'comment' => ['%%%']];
    }

    #[DataProvider('markers')]
    public function testContinuedAltFence(string $marker): void
    {
        $result = Carve::importDocument("<p><img src=\"u\" alt=\"a\n{$marker} c\"></p>", ...Opts::import(['from' => 'html']));
        self::assertSame("![a\n\\{$marker} c](u)\n", $result->source);
        self::assertNotContains('structure-unspellable', array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics));
    }
}
