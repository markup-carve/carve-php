<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class GfmAdjacentFootnoteDefinitionTest extends TestCase
{
    public function testFootnoteAfterLinkDefinitionKeepsItsOwnKind(): void
    {
        $input = "[see [x][r] and [^a]]{.c}\n\n[r]: /url\n[^a]: note\n";
        $expected = "[see [x][r] and [^a]]{.c}\n\n[^a]: note\n\n[r]: /url\n";
        self::assertSame(
            $expected,
            Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'attributes' => true, 'inlineFootnotes' => true]))->source,
        );
        self::assertSame(
            "x [^a]\n\n[^a]: note\n\n[r]: /url\n",
            Carve::importDocument("x [^a]\n\n[r]: /url\n[^a]: note\n", ...Opts::import(['from' => 'gfm']))->source,
        );
    }
}
