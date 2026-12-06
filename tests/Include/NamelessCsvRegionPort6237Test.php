<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports the nameless-opener case from 0.1.18 tests/TestCase/Transform/ARegionMarkerLineInATableIncludeIsNoRecordTest.php.
 */
final class NamelessCsvRegionPort6237Test extends TestCase
{
    public function testNamelessOpenerIsARecord(): void
    {
        $resolver = static fn (): array => ['text' => "#region\n1\n", 'id' => 'd.csv'];
        $result = Carve::renderWithDiagnostics("{table}\n{{ d.csv @code:csv }}\n", ...Opts::render(['includes' => $resolver]));

        $this->assertSame(
            "<table>\n  <thead>\n    <tr><th scope=\"col\">#region</th></tr>\n  </thead>\n"
                . "  <tbody>\n    <tr><td>1</td></tr>\n  </tbody>\n</table>",
            $result->html,
        );
        $this->assertSame([], $result->codes());
    }

    public function testValidMarkerStillCountsAsNoRecord(): void
    {
        $resolver = static fn (): array => ['text' => "#region r\na\n#endregion r\nb\n", 'id' => 'd.csv'];
        $result = Carve::renderWithDiagnostics("{table}\n{{ d.csv @code:csv }}\n", ...Opts::render(['includes' => $resolver]));

        $this->assertStringNotContainsString('region', $result->html);
        $this->assertStringContainsString('<th scope="col">a</th>', $result->html);
        $this->assertStringContainsString('<td>b</td>', $result->html);
    }
}
