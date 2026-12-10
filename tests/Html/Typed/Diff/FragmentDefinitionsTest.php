<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\Typed\Diff\FragmentDefinitions;
use PHPUnit\Framework\TestCase;

final class FragmentDefinitionsTest extends TestCase
{
    public function testFragmentTakesOnlyTheDefinitionsItNames(): void
    {
        $doc = Carve::parse(
            "[a]: /a\n\n[b]: /b\n\n[^n]: note [y][c] {{ \$v }}\n\n[c]: /c\n\n[a]: /dup\n\n*[HTML]: Hyper\n\n"
            . "{\$v}: S [z][d]\n\n[d]: /d\n\n{\$w}: W\n\nPara [x][a] and [^n].\n",
        );
        $children = $doc->children;
        $paragraph = $children[9];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $definitions = new FragmentDefinitions($doc);

        // The note names c and snippet v; v names d. b, HTML and w stay out; both definitions of a stay, in order.
        self::assertSame(
            [$children[0], $children[2], $children[3], $children[4], $children[6], $children[7]],
            $definitions->for($paragraph),
        );
        self::assertSame([], $definitions->for(Carve::parse("Plain.\n")->children[0]));
        self::assertCount(9, $definitions->all());
    }
}
