<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 tests/TestCase/Transform/IncludeSelectionTest.php nested block cases.
 */
final class NestedSectionPort6235Test extends TestCase
{
    public function testHeadingInAdmonitionEndsAtItsPeer(): void
    {
        $source = "::: note\n## Q\n\nin\n\n### Sub\n\nmore\n\n## R\n\nno\n:::\n\nafter\n";
        $resolver = static fn (): array => ['text' => $source, 'id' => 'r.crv'];
        $result = Carve::renderWithDiagnostics('{{ r.crv #Q }}', ...Opts::render(['includes' => $resolver]));

        $expected = "<section id=\"Q\">\n  <h2>Q</h2>\n  <p>in</p>\n"
            . "  <section id=\"Sub\">\n    <h3>Sub</h3>\n    <p>more</p>\n  </section>\n</section>";
        $this->assertSame($expected, $result->html);
        $this->assertSame([], $result->codes());
    }

    public function testBlockInDefinitionDescriptionIsSelectable(): void
    {
        $resolver = static fn (): array => ['text' => ":: term\n: {#dd}\n  def para\n", 'id' => 'r.crv'];
        $result = Carve::renderWithDiagnostics('{{ r.crv #dd }}', ...Opts::render(['includes' => $resolver]));

        $this->assertSame('<p id="dd">def para</p>', $result->html);
        $this->assertSame([], $result->codes());
    }
}
