<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports case `numeric-cols-past-width` of 0.1.18 tests/TestCase/Transform/TableIncludeSelectionTest.php: a numeric
 * `cols` range past the last column is refused (C2-N-047) and the include stays literal (C2-N-070).
 */
final class NumericColsPastWidthPortTest extends TestCase
{
    public function testRangePastTheLastColumnIsRefused(): void
    {
        $resolver = static fn (): array => ['text' => "A,1,2\nB,3,4\n", 'id' => 'data.csv'];
        $result = Carve::parseWithDiagnostics(
            "{table header-rows=0}\n{{ data.csv @code:csv @cols:2-9 }}\n",
            Opts::of(['includes' => ['resolver' => $resolver]]),
        );

        $this->assertSame(['include-cols-invalid'], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
        $this->assertSame('<p>{{ data.csv @code:csv @cols:2-9 }}</p>', Carve::render($result->tree));
    }

    public function testShortRecordStaysShortUnderARange(): void
    {
        $resolver = static fn (): array => ['text' => "a,b,c\nd,e\n", 'id' => 'data.csv'];
        $result = Carve::renderWithDiagnostics(
            "{table header-rows=0}\n{{ data.csv @code:csv @cols:2-3 }}\n",
            ...Opts::render(['includes' => $resolver]),
        );

        $this->assertSame(
            "<table>\n  <tbody>\n    <tr><td>b</td><td>c</td></tr>\n    <tr><td>e</td></tr>\n  </tbody>\n</table>",
            $result->html,
        );
    }

    public function testNamedColumnKeepsItsPlaceInAShortRecord(): void
    {
        $resolver = static fn (): array => ['text' => "A,B,C\na,b\n", 'id' => 'data.csv'];
        $result = Carve::renderWithDiagnostics(
            "{table}\n{{ data.csv @code:csv @cols:\"C,A\" }}\n",
            ...Opts::render(['includes' => $resolver]),
        );

        $this->assertStringContainsString('<tr><td></td><td>a</td></tr>', $result->html);
    }
}
