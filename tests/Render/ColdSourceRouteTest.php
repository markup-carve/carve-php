<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ColdSourceRouteTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testDefaultSourceTable(): void
    {
        self::assertSame(
            "<table>\n  <thead>\n    <tr><th scope=\"col\">A</th><th scope=\"col\">B</th></tr>\n"
                . "  </thead>\n  <tbody>\n    <tr><td>a</td><td>b</td></tr>\n  </tbody>\n</table>",
            Carve::render("|= A |= B |\n| a | b |\n"),
        );
    }
}
