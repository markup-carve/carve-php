<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeDependency;
use MarkupCarve\Carve\Include\IncludeRange;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6887: `includeDependencies()` gives `IncludeDependency` records, with the directive range on request, as
 * carve-js does.
 */
final class IncludeDependencyRecordTest extends TestCase
{
    public function testDependenciesAreRecordsWithoutARangeByDefault(): void
    {
        $deps = Carve::includeDependencies("Intro.\n\n{{ a.crv }}\n");

        self::assertEquals([new IncludeDependency('a.crv', null, null, false)], $deps);
    }

    public function testARangeIsTheDirectiveBytes(): void
    {
        $source = "Intro.\n\n{{ a.crv }}\n";
        $fromSource = Carve::includeDependencies($source, ranges: true);
        $fromTree = Carve::includeDependencies(Carve::parse($source), ranges: true);

        self::assertEquals(new IncludeRange(8, 19), $fromSource[0]->range);
        self::assertSame('{{ a.crv }}', substr($source, 8, 11));
        self::assertEquals($fromSource, $fromTree);
    }

    public function testATreeWithoutPositionsHasNoRange(): void
    {
        $deps = Carve::includeDependencies(Carve::parse("{{ a.crv }}\n", positions: false), ranges: true);

        self::assertNull($deps[0]->range);
    }
}
