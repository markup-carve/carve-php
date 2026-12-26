<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-js#6958: an import reports a Djot `(1)` list marker and an empty heading, which Carve cannot hold.
 */
final class SilentLosses6958Test extends TestCase
{
    /**
     * @var string
     */
    private const HEADING = 'import-structure-repaired: Empty heading dropped';

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function imports(): iterable
    {
        yield 'one marker' => ['djot', "(1) x\n", [self::marker('1')]];
        yield 'authored delimiter' => ['djot', "{data-delim=\")\"}\n(1) x\n", [self::marker('1')]];
        yield 'one entry per list' => ['djot', "(1) x\n(2) y\n", [self::marker('1')]];
        yield 'nested list' => ['djot', "(a) x\n\n- b\n\n  (i) c\n", [self::marker('a'), self::marker('i')]];
        yield 'list in a list' => ['djot', "(1) (1) a\n", [self::marker('1'), self::marker('1')]];
        yield 'note called twice' => ['djot', "x[^1] y[^1]\n\n[^1]: (1) a\n", [self::marker('1')]];
        yield 'period' => ['djot', "1. x\n", []];
        yield 'closing parenthesis' => ['djot', "1) x\n", []];
        yield 'paragraph text' => ['djot', "p\n(1) x\n", []];
        yield 'djot heading at the root' => [
            'djot', "a\n\n#\n", ['structure-unspellable: Carve source cannot spell a heading node here'],
        ];

        foreach (['markdown', 'gfm'] as $format) {
            yield $format . ' heading' => [$format, "a\n\n##\n\nb\n", [self::HEADING]];
            yield $format . ' closed heading' => [$format, "a\n\n## ##\n\nb\n", [self::HEADING]];
            yield $format . ' heading in an item' => [$format, "- #\n- b\n", [self::HEADING]];
            yield $format . ' heading in a quote' => [$format, "> #\n", [self::HEADING]];
            yield $format . ' two headings' => [$format, "#\n\n##\n", [self::HEADING, self::HEADING]];
            yield $format . ' heading with text' => [$format, "# a\n", []];
        }

        yield 'html, C2-M-069' => ['html', '<p>a</p><h2></h2>', []];
    }

    /**
     * @param string $format
     * @param string $input
     * @param list<string> $expected
     */
    #[DataProvider('imports')]
    public function testReportsTheLoss(string $format, string $input, array $expected): void
    {
        $losses = [];
        foreach (Carve::importDocument($input, ...Opts::import(['from' => $format]))->diagnostics as $entry) {
            if ($entry->channel->value !== 'import-assessment') {
                $losses[] = $entry->code->value . ': ' . $entry->message;
            }
        }

        self::assertSame($expected, $losses);
    }

    public function testTheSourceStays(): void
    {
        self::assertSame(". x\n", Carve::importDocument("(1) x\n", ...Opts::import(['from' => 'djot']))->source);
        self::assertSame("a\n\nb\n", Carve::importDocument("a\n\n##\n\nb\n", ...Opts::import(['from' => 'markdown']))->source);
    }

    private static function marker(string $style): string
    {
        return "import-element-mapped: Djot list delimiter ({$style}) has no counterpart in Carve";
    }
}
