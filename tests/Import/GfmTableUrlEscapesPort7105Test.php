<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

// Port of carve-js 0.1.17 test/markdown-table-backslash-runs.test.ts.
final class GfmTableUrlEscapesPort7105Test extends TestCase
{
    public function testBareUrlContinuesPastEscapedPipeInATable(): void
    {
        $source = Carve::importDocument("| https://e.com/a\\|b | z |\n|---|---|\n", ['from' => 'gfm'])->source;
        $this->assertSame("|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n", $source);
        $this->assertSame(
            "<table>\n  <thead>\n"
                . '    <tr><th scope="col"><a href="https://e.com/a%7Cb">https://e.com/a|b</a></th>'
                . "<th scope=\"col\">z</th></tr>\n  </thead>\n</table>",
            Carve::render($source),
        );
    }

    public function testOnlyAnAuthoredBareUrlIsRejoined(): void
    {
        $this->assertSame(
            "|= [https://e.com/a\\|b\\|c](https://e.com/a%7Cb%7Cc) |= z |\n",
            Carve::importDocument("| https://e.com/a\\|b\\|c | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= [https://e.com/a](https://e.com/a)\\|b |= z |\n",
            Carve::importDocument("| [https://e.com/a](https://e.com/a)\\|b | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= [https://e.com/a\\|bc](https://e.com/a%7Cbc) |\n",
            Carve::importDocument(
                "| https://e.com/a\\|b | https://e.com/a\\|bc |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }
}
