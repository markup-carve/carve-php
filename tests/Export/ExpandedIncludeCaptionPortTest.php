<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 TableIncludeSelectionTest, caption-follows-directive.
 */
final class ExpandedIncludeCaptionPortTest extends TestCase
{
    public function testOnlyTheExpandedChildCaptionIsExported(): void
    {
        $resolver = static fn (): array => ['text' => "Name,Price\nA,1\n", 'id' => 'data.csv'];
        $tree = Carve::parse("{table}\n{{ data.csv @code:csv @rows:2-2 }}\n^ Plans\n", Opts::of(['includes' => $resolver]));

        self::assertSame("| Name | Price |\n| --- | --- |\n| A | 1 |\n\nPlans\n", Carve::writeTo('markdown', $tree));
        self::assertSame("Name | Price\nA | 1\nPlans\n", Carve::writeTo('plain', $tree));
    }
}
