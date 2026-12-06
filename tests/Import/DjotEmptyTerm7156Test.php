<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

// carve#7156: through the Djot import an empty term keeps an empty line comment, as an empty item does; HTML input
// still drops it (C2-M-069). Ports the carve-js test `import/test/djot-empty-term-7156.test.ts`.
final class DjotEmptyTerm7156Test extends TestCase
{
    public function testEmptyTerm(): void
    {
        $result = Carve::importDocument(": ```\n  ok\n  ```\n", ...Opts::import(['from' => 'djot']));

        $this->assertSame(":: %%\n: ```\n  ok\n  ```\n", $result->source);
        $this->assertSame(
            "<dl>\n  <dt></dt>\n  <dd>\n    <pre><code>ok\n</code></pre>\n  </dd>\n</dl>",
            Carve::render($result->source),
        );
    }

    public function testEmptyTermAfterAFullEntry(): void
    {
        $this->assertSame(
            ":: a\n: b\n:: %%\n: ```\n  x\n  ```\n",
            Carve::importDocument(": a\n\n  b\n\n: ```\n  x\n  ```\n", ...Opts::import(['from' => 'djot']))->source,
        );
    }

    public function testHtmlStillDropsAnEmptyTerm(): void
    {
        $this->assertStringNotContainsString(
            '%%',
            Carve::importDocument('<dl><dt></dt><dd>x</dd></dl>', ...Opts::import(['from' => 'html']))->source,
        );
    }
}
