<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class StanzaPrefix8341Test extends TestCase
{
    public function testStanzaMathKeepsItsContainerAndReportsTheSpan(): void
    {
        $cases = [
            [
                '<blockquote><div class="line-block" data-carve-line-block=""><p><em>'
                    . "<span class=\"math inline\">\\(c\nd\\)</span></em></p></div></blockquote>",
                "> ::: |\n> /$`c\n> d`/\n> :::\n",
                '/children/0/children/0/children/0/children/0/children/0',
            ],
            [
                '<blockquote><ul><li><div class="line-block" data-carve-line-block=""><p><em>'
                    . "<span class=\"math inline\">\\(a\n\nb\\)</span></em></p></div></li></ul></blockquote>",
                "> - ::: |\n>   /$`a\n>\n>   b`/\n>   :::\n",
                '/children/0/children/0/children/0/children/0/children/0/children/0/children/0',
            ],
        ];
        foreach ($cases as [$html, $source, $path]) {
            $result = Carve::importDocument($html);
            self::assertSame($source, $result->source);
            self::assertCount(1, $result->diagnostics);
            self::assertSame('structure-unspellable', $result->diagnostics[0]->code->value);
            self::assertSame($path, $result->diagnostics[0]->path);
        }
    }
}
