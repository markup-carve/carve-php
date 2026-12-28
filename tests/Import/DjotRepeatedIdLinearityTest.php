<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The Djot reader copied its whole list of taken ids once per id.
 */
final class DjotRepeatedIdLinearityTest extends TestCase
{
    public function testRepeatedIdsOnOneTextAreLinear(): void
    {
        $small = 'x' . str_repeat('{#a}', 8_000);
        $large = 'x' . str_repeat('{#a}', 128_000);
        $import = static fn (string $source) => Carve::importDocument($source, ...Opts::import(['from' => 'djot']));
        $excess = Linearity::excess(static fn () => $import($small), static fn () => $import($large), 16, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }
}
