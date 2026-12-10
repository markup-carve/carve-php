<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-125: a construct the parse reads inside a link that did not form is reported (carve#6802), and a
 * bracketed node that ends early cuts its list. Expected outputs are current carve-js (Stage B, carve#6579).
 */
final class UnformedLinkRoundsTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function cases(): array
    {
        return [
            'footnote reference inside a collapsed label' => [
                "\\[^[\\` [`[[^]]\\]][]\\[\n",
                "\\[^[\\` [`[[^]]\\]][][\n",
                true,
            ],
            'note that ends early before text brackets' => [
                "\\[^[\\`[`[[^]a\\[]][]][\\[\n",
                "\\[^[\\`[`[[^]a\\[]][]][[\n",
                false,
            ],
            // Under normalize the trailing backslash stays, as in carve-js (see the test below).
            'code span inside a collapsed label' => [
                "\\[^[\\`[`]`[[^]\\[]][]\\[\n",
                "\\[^[\\`[`]`[[^]\\[]][][\n",
                false,
            ],
        ];
    }

    public function testCodeSpanInsideACollapsedLabelKeepsItsSourceUnderNormalize(): void
    {
        $source = "\\[^[\\`[`]`[[^]\\[]][]\\[\n";
        $written = Carve::formatWithDiagnostics($source, Opts::of(['normalize' => true]));

        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    #[DataProvider('cases')]
    public function testFormat(string $source, string $expected, bool $normalized): void
    {
        foreach ($normalized ? [[], ['normalize' => true]] : [[]] as $options) {
            $written = Carve::formatWithDiagnostics($source, Opts::of($options));
            self::assertSame($expected, $written->source);
            self::assertSame([], $written->diagnostics);
            self::assertSame($expected, Carve::format($expected, Opts::of($options)));
        }
    }
}
