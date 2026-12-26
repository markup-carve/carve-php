<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\TestCase;

final class StanzaPrefix8341Test extends TestCase
{
    public function testStanzaMathKeepsItsContainerAndReportsTheEmphasisAndTheSpan(): void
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
            self::assertSame(
                [
                    'structure-unspellable ' . substr($path, 0, -strlen('/children/0')),
                    'structure-unspellable ' . $path,
                ],
                array_map(
                    static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
                    $result->diagnostics,
                ),
            );
        }
    }
}
