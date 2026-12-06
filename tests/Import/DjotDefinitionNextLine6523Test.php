<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotDefinitionNextLine6523Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function definitions(): iterable
    {
        yield 'the ticket' => ["[link][]\n\n[link]:\n  https://example.com\n", "[link](https://example.com)\n"];
        yield 'a destination over three lines' => ["[a][]\n\n[a]: /u\n  /v\n   /w\n", "[a](/u/v/w)\n"];
        yield 'two definitions' => ["[a][] [b][]\n\n[a]:\n  /a\n[b]:\n  /b\n", "[a](/a) [b](/b)\n"];
        yield 'a word that opens a block elsewhere' => ["[a][]\n\n[a]:\n  #b\n", "[a](#b)\n"];
        yield 'in a quote' => ["[a][]\n\n> [a]:\n>   /u\n", "[a](/u)\n\n>\n"];
        yield 'below an item paragraph' => ["[a][]\n\n- p\n\n  [a]:\n    /u\n", "[a](/u)\n\n- p\n"];
        yield 'past the marker line column' => ["[a][]\n\n- [a]:\n   /u\n  t\n", "[a](/u)\n\n- t\n"];
        yield 'at the marker line column' => ["[a][]\n\n- [a]: /u\n  t\n", "[a](/u)\n\n- t\n"];
        yield 'at the marker line column, glued' => ["[a][]\n\n- [a]:/u\n  t\n", "[a](/u)\n\n- t\n"];
        yield 'on a description marker line' => ["[a][]\n\n: [a]:\n    /u\n\n  d\n", "[a](/u)\n\n:: d\n: %%\n"];
        yield 'glued on a task marker line' => ["[a][]\n\n- [ ] [a]:/u\n  t\n", "[a](/u)\n\n- [ ] t\n"];
        yield 'glued on a letter marker line' => ["[a][]\n\na. [a]:/u\n   t\n", "[a](/u)\n\na. t\n"];
        yield 'two words' => ["[a][]\n\n[a]: /u\n  b c\n", "[a](/u)\n\nb c\n"];
        yield 'an unindented word' => ["[a][]\n\n[a]: /u\nb\n", "[a](/u)\n\nb\n"];
    }

    #[DataProvider('definitions')]
    public function testDestinationContinuesOnIndentedLines(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
