<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7445, carve#7458: GFM references whose label or form has no Carve spelling.
final class GfmUnspellableReferences7445Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function reservedLabelProvider(): array
    {
        return [
            'a shortcut reference' => ["See[^my ref].\n\n[^my ref]: https://example.com\n", "See[\\^my ref](https://example.com).\n"],
            'a collapsed and a full reference' => [
                "See [^my ref][] and [text][^my ref].\n\n[^my ref]: https://example.com\n",
                "See [\\^my ref](https://example.com) and [text](https://example.com).\n",
            ],
            'a line that is no definition' => [
                "See[^my ref].\n\n[^my ref]: A longer note text.\n",
                "See\\[^my ref].\n\n\\[^my ref]: A longer note text.\n",
            ],
            'references in a table' => [
                "| [^a b] | [t][^a b] |\n|---|---|\n\n[^a b]: /u \"T\"\n",
                "|= [\\^a b](/u \"T\") |= [t](/u \"T\") |\n",
            ],
            'images' => ["![^a b] and ![t][^a b]\n\n[^a b]: /u\n", "![^a b](/u) and ![t](/u)\n"],
            'a reference in a note' => ["a[^n]\n\n[^n]: see [^a b]\n\n[^a b]: /u\n", "a[^n]\n\n[^n]: see [\\^a b](/u)\n"],
            'an unused definition' => ["x\n\n[^a b]: /u\n", "x\n"],
            'an escaped caret' => ["[\\^x]\n\n[\\^x]: /u\n", "[\\^x](/u)\n"],
            'the same text and destination under another label' => [
                "[^a b] and [^a b][ok]\n\n[^a b]: /u\n[ok]: /u\n",
                "[\\^a b](/u) and [\\^a b][ok]\n\n[ok]: /u\n",
            ],
            'an explicit empty title' => ["[^a b]\n\n[^a b]: /u \"\"\n", "[\\^a b](/u \"\")\n"],
            'a mention label' => ["Thanks [@bob] and [Al][@al].\n\n[@bob]: /bob\n[@al]: /al\n", "Thanks [\\@bob](/bob) and [Al](/al).\n"],
        ];
    }

    #[DataProvider('reservedLabelProvider')]
    public function testWritesAReferenceToAReservedLabelInline(string $input, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testReadsACommonMarkLabelWithoutASpaceTheSameWay(): void
    {
        $source = Carve::importDocument("[^a] [t][^a]\n\n[^a]: /u\n", ...Opts::import(['from' => 'markdown']))->source;

        $this->assertSame("[\\^a](/u) [t](/u)\n", $source);
    }

    /**
     * @return array<array{string}>
     */
    public static function escapedTextProvider(): array
    {
        return [["What's new"], ['say "x"'], ['see @bob'], ['a -- b'], ['a...b'], [':smile:'], ['a /b/ c']];
    }

    #[DataProvider('escapedTextProvider')]
    public function testWritesAReferenceWithAnEscapeInFull(string $text): void
    {
        foreach (['', '[]'] as $tail) {
            $source = Carve::importDocument("See [{$text}]{$tail}.\n\n[{$text}]: /u\n", ...Opts::import(['from' => 'gfm']))->source;

            $this->assertStringContainsString("][{$text}]", $source);
            $this->assertStringContainsString('<a href="/u">', Carve::render($source));
        }
    }

    /**
     * @return array<array{string}>
     */
    public static function keptFormProvider(): array
    {
        return [
            ["[PR #12], [v1.0.0][], [foo_bar] and [C++]\n\n[PR #12]: /a\n\n[v1.0.0]: /b\n\n[foo_bar]: /c\n\n[C++]: /d\n"],
            ["![logo]\n\n[logo]: /u\n"],
            ["> ![logo]\n\n[logo]: /u\n"],
            ["- ![logo]\n\n[logo]: /u\n"],
            ["![logo][]\n\n[logo]: /u\n"],
        ];
    }

    #[DataProvider('keptFormProvider')]
    public function testKeepsAFormThatReadsBack(string $input): void
    {
        $this->assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testKeepsTextThatTheWriterEscapesOutsideALabel(): void
    {
        $input = "[~x~][]\n\n[~x~]: /u\n";

        $this->assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'markdown']))->source);
    }
}
