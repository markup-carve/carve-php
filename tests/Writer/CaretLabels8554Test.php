<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8554, carve-php#7699, carve-php#7671 (C2-I-087, C2-I-089, C2-W-125 case eight): the escapes around a text `^[`
 * and the caret pairs behind it, also where a no-break space at the line end is lost.
 */
final class CaretLabels8554Test extends TestCase
{
    /**
     * @return array<int, array{string, string, list<string>}>
     */
    public static function formats(): array
    {
        return [
            [
                "^\\[a] [^]\\ \r",
                "^\\[a] \\[^]\u{A0}\n",
                ['structure-unspellable /children/0/children/1', 'field-unspellable /children/0/children/2/value'],
            ],
            ["^\\[a] [^]\u{A0}", "^\\[a] \\[^]\u{A0}\n", []],
            [
                "^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\\ \r",
                "^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\u{A0}\n",
                ['structure-unspellable /children/0/children/6', 'field-unspellable /children/0/children/7/value'],
            ],
            ["^[a\\][\\^\\\n](u)", "^\\[a][\\^\\\n](u)\n", []],
            ["::: \\\n^[a\\][^\n](u)\n:::\n", "::: \\\n^[a\\][^\n](u)\n:::\n", []],
            ['{_a\\[_}^[c\\][^[x]][]\\]\\]', "{_a\\[_}^[c\\][^[x]][]\\]\\]\n", []],
            ['^[a\\][\\^b](u)[\\^][x][^][]', "^[a\\][\\^b](u)[\\^][x][^][]\n", []],
            [
                "^[a\\][\\^b](u)[^]\\ \r",
                "^\\[a][\\^b](u)\\[^]\u{A0}\n",
                ['structure-unspellable /children/0/children/3', 'field-unspellable /children/0/children/4/value'],
            ],
            ["^[a\\][^\\[ %% a\nb](u)[^\n](u)", "^[a\\][^\\[ %% a\nb](u)[^\n](u)\n", []],
            ["^[a\\][^\\[ %% a\nb](u)[\\^][]", "^[a\\][^\\[ %% a\nb](u)[\\^][]\n", []],
            ["^[\\]^[\\]\\[\\][\\^\\\n](u)*\\[^b\\]\\]*[^][]", "^[\\]^[\\]\\[\\][\\^\\\n](u)*\\[^b\\]\\]*[^][]\n", []],
            ["^[\\][\\^\\\n](u)[^] [\\^][x][", "^[\\][\\^\\\n](u)[^] [\\^][x][\n", []],
            ['^[\\][\\^b](u)^[\\[\\][\\^][x][^][]', "^\\[\\][\\^b](u)^[\\[\\][\\^][x][^][]\n", []],
            [
                "| \\[x](u) a\\ \r",
                "\\| \\[x](u) a\u{A0}\n",
                ['structure-unspellable /children/0/children/1', 'field-unspellable /children/0/children/2/value'],
            ],
        ];
    }

    /**
     * @return array<int, array{string, string, list<string>}>
     */
    public static function writes(): array
    {
        return [
            [
                "^\\[a] [^]\\ \r",
                "^\\[a] \\[^]\u{A0}\n",
                ['structure-unspellable /children/0/children/1', 'field-unspellable /children/0/children/2/value'],
            ],
            ["^\\[a] [^]\u{A0}", "^\\[a] \\[^]\u{A0}\n", []],
            [
                "^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\\ \r",
                "^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\u{A0}\n",
                ['structure-unspellable /children/0/children/6', 'field-unspellable /children/0/children/7/value'],
            ],
            ["^[a\\][\\^\\\n](u)", "^\\[a][\\^\\\n](u)\n", []],
            ["::: \\\n^[a\\][^\n](u)\n:::\n", "::: \\\n^[a\\][^\n](u)\n:::\n", []],
            ['{_a\\[_}^[c\\][^[x]][]\\]\\]', "{_a\\[_}^[c\\][^[x]][]\\]\\]\n", []],
            ['^[a\\][\\^b](u)[\\^][x][^][]', "^[a\\][\\^b](u)[\\^][x][^][]\n", []],
            [
                "^[a\\][\\^b](u)[^]\\ \r",
                "^\\[a][\\^b](u)\\[^]\u{A0}\n",
                ['structure-unspellable /children/0/children/3', 'field-unspellable /children/0/children/4/value'],
            ],
            ["^[a\\][^\\[ %% a\nb](u)[^\n](u)", "^\\[a\\][\\^\\[ %% a\nb](u)\\[^\n](u)\n", []],
            ["^[a\\][^\\[ %% a\nb](u)[\\^][]", "^[a\\][^\\[ %% a\nb](u)[\\^][]\n", []],
            ["^[\\]^[\\]\\[\\][\\^\\\n](u)*\\[^b\\]\\]*[^][]", "^[\\]^[\\]\\[\\][\\^\\\n](u)*\\[^b\\]\\]*[^][]\n", []],
            ["^[\\][\\^\\\n](u)[^] [\\^][x][", "^[\\][\\^\\\n](u)[^] [\\^][x][\n", []],
            ['^[\\][\\^b](u)^[\\[\\][\\^][x][^][]', "^\\[\\][\\^b](u)^[\\[\\][\\^][x][^][]\n", []],
            ['^ ^[\\]*[^`]`[ab]][]*', "\\^ ^[\\]*[^`]`[ab]][]*\n", []],
            [
                "| \\[x](u) a\\ \r",
                "\\| \\[x](u) a\u{A0}\n",
                ['structure-unspellable /children/0/children/1', 'field-unspellable /children/0/children/2/value'],
            ],
            ['^[[\\]*^*[^][^a[b]{}][]', "^[[]*^*[^\\][^a[b]{}][]\n", []],
            ["^[[\\]*^*[^][^a[b]{}][]\n\n`[^][]`\n", "^[[]*^*[^\\][^a[b]{}][]\n\n`[^][]`\n", []],
            ["^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\u{A0}", "^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\u{A0}\n", []],
            ['^[a\\][\\]\\][^][]\\][b](u)[^][]', "^[a\\][\\]\\][^][]\\][b](u)[^][]\n", []],
            ['^[a\\][^][]\\][b](u)[^][]', "^[a\\][^][]\\][b](u)[^][]\n", []],
        ];
    }

    /**
     * @param string $input
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('formats')]
    public function testAFormatEscapesTheLabel(string $input, string $source, array $losses): void
    {
        $result = Carve::formatWithDiagnostics($input);

        self::assertSame([$source, $losses], [$result->source, self::losses($result)]);
        self::assertSame($source, Carve::format($source));
    }

    /**
     * @param string $input
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('writes')]
    public function testAWriteFromTheTreeEscapesTheLabel(string $input, string $source, array $losses): void
    {
        $result = Carve::writeWithDiagnostics(Carve::parse($input));

        WrittenAs::assert($source, $result->source);
        self::assertSame($losses, self::losses($result));
    }

    public function testAnImportedLinkWithACaretAndABreakLeavesTheNoteEscaped(): void
    {
        self::assertSame(
            "^\\[a]][\\^\\\n](u)\n",
            Carve::importDocument('<p>^[a]]<a href="u">^<br></a></p>')->source,
        );
    }

    /**
     * @return list<string>
     */
    private static function losses(WriteResult $result): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value . ' ' . $d->path, $result->diagnostics);
    }
}
