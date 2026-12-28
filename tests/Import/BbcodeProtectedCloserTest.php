<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-077: only its own closer ends a protected tag, so an unfinished tag in the content hides nothing.
 */
final class BbcodeProtectedCloserTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function inputs(): array
    {
        return [
            'an unfinished tag in code' => ['[code]s = "[a b";[/code]', "```\ns = \"[a b\";\n```\n"],
            'and markup behind it' => ["[code]s = \"[a b\";[/code]\n\n[b]Next[/b]", "```\ns = \"[a b\";\n```\n\n*Next*\n"],
            'a lone bracket in code' => ["[code]print(\"[\")[/code]\n[b]OK[/b]", "```\nprint(\"[\")\n```\n\n*OK*\n"],
            'an unfinished value' => ['[c][b=[/c] [i]y[/i]', "`[b=` /y/\n"],
            'icode, closed in capitals' => ['[icode][a b[/ICODE] [i]y[/i]', "`[a b` /y/\n"],
            'noparse' => ['[noparse][a b[/noparse] [i]y[/i]', "[a b /y/\n"],
            'tags stay text' => ['[c][b]x[/b] [/b y[/c] [i]z[/i]', "`[b]x[/b] [/b y` /z/\n"],
            'a closer with a space' => ['[c]x[/c ] y', "`x` y\n"],
            'no closer' => ['[b]a[/b] [code]x [i]y[/i]', "*a* [code]x [i]y[\\/i]\n"],
            'a bracket outside of code' => ['see [1 [b]x[/b]', "see [1 *x*\n"],
            'a value behind a space' => ['[url http://x.org]t[/url]', "[t](http://x.org)\n"],
        ];
    }

    #[DataProvider('inputs')]
    public function testAnUnfinishedTagHidesNoCloser(string $input, string $source): void
    {
        $result = Carve::importDocument($input, null, new PhpImport(ImportFormat::Bbcode));

        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
