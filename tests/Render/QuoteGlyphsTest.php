<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-rs 0.1.14 `tests/quotes_only_typography.rs` (carve#7082, #7091, #7095), as carve-js
 * `test/quote-glyphs-7082-7091-7095.test.ts` does: the 0.1 quotes-source mode is `carve.smartQuotes` with straight glyphs.
 */
final class QuoteGlyphsTest extends TestCase
{
    private static function straight(): Bundle
    {
        return SmartQuotes::bundle('en', '"', '"', "'", "'");
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     */
    private static function html(string $source, array $options = []): string
    {
        return Carve::render($source, ...Opts::render($options + ['extensions' => [self::straight()], 'smartTypography' => true]));
    }

    public function testApostropheTakesTheClosingSingleQuote(): void
    {
        $this->assertSame('<p>He said "hi"; it\'s fine…</p>', self::html("He said \"hi\"; it's fine...\n"));
    }

    public function testGeneratedTextWritesTheCustomGlyphs(): void
    {
        $this->assertSame(
            "<ul class=\"task-list\">\n"
            . "  <li class=\"task\" style=\"list-style: none\"><input type=\"checkbox\" disabled aria-label=\"&quot;q&quot;\"> \"q\"</li>\n"
            . '</ul>',
            self::html("- [ ] \"q\"\n"),
        );
        $this->assertStringContainsString(
            'aria-label="Don&apos;t &quot;guess&quot;… a–b"',
            self::html("- [ ] Don't \"guess\"... a--b\n"),
        );
        $this->assertSame(
            "<section id=\"Q\">\n  <h1>\"Q\"</h1>\n  <p><a href=\"#Q\">\"Q\"</a></p>\n</section>",
            self::html("# \"Q\"\n\n</#Q>\n"),
        );
        $bundle = Bundle::merge(self::straight(), IndexTerms::bundle());
        $result = Carve::renderWithDocumentTransforms(
            ":index[\"quoted\" term]\n\n::: index\n:::\n",
            $bundle->transforms(),
            ...Opts::render(['extensions' => [$bundle], 'smartTypography' => true]),
        );
        $this->assertStringContainsString('aria-label="Back to &quot;quoted&quot; term"', $result->html);
    }

    /**
     * @return array<string, array{0: \MarkupCarve\Carve\Export\MarkdownExporter|\MarkupCarve\Carve\Export\PlainTextExporter|\MarkupCarve\Carve\Export\AnsiExporter}>
     */
    public static function exporters(): array
    {
        return [
            'markdown' => [new MarkdownExporter()],
            'plain' => [new PlainTextExporter()],
            'ansi' => [new AnsiExporter()],
        ];
    }

    #[DataProvider('exporters')]
    public function testExportsWriteTheCustomGlyphs(MarkdownExporter|PlainTextExporter|AnsiExporter $exporter): void
    {
        $tree = Carve::parse("He said \"hi\"... a--b\n");
        $this->assertSame("He said \"hi\"… a–b\n", $exporter->export($tree, Opts::of(['extensions' => [self::straight()]]))->output);
        $this->assertSame("He said “hi”… a–b\n", $exporter->export($tree)->output);
    }

    public function testSmartTypographyOffAndAuthoredGlyphsChangeNothing(): void
    {
        $off = self::html("He said \"hi\"; it's fine...\n", ['smartTypography' => false]);
        $this->assertSame('<p>He said "hi"; it\'s fine...</p>', $off);
        $this->assertSame('<p>“typed” ‘quotes’ it’s</p>', self::html("“typed” ‘quotes’ it’s\n"));
        $options = ['extensions' => [self::straight()], 'smartTypography' => false];
        $plain = (new PlainTextExporter())->export(Carve::parse("\"hi\"\n"), Opts::of($options));
        $this->assertSame("\"hi\"\n", $plain->output);
    }

    public function testGeneratedVariantsMatchTheDefaultRenderStraightened(): void
    {
        $sources = self::variants();
        $this->assertGreaterThanOrEqual(1000, count($sources));
        $found = [];
        foreach ($sources as $source) {
            array_push($found, ...self::difference($source));
        }
        $this->assertSame([], array_slice($found, 0, 5));
    }

    /**
     * Quote shapes inside container, mark and link hosts, with tails that carry other smart punctuation.
     *
     * @return array<string>
     */
    private static function variants(): array
    {
        $quotes = ['"q"', "'q'", "it's", '"it\'s"', "rock 'n' roll", "'90s", '"a" \'b\''];
        $hosts = [
            static fn (string $t): string => $t,
            static fn (string $t): string => '> ' . $t,
            static fn (string $t): string => '- ' . $t,
            static fn (string $t): string => '- [ ] ' . $t,
            static fn (string $t): string => '# ' . $t,
            static fn (string $t): string => '*' . $t . '*',
            static fn (string $t): string => '[' . $t . '](u)',
            static fn (string $t): string => '{' . $t . '}{.c}',
            static fn (string $t): string => '| ' . $t . ' |',
            static fn (string $t): string => '# ' . $t . "\n\n</#" . (trim((string)preg_replace('/\W+/u', '-', $t), '-') ?: 'x') . '>',
        ];
        $out = [];
        foreach ($quotes as $quote) {
            foreach ($hosts as $host) {
                foreach (['', '...', ' a--b', ' and more', '; x', ' "t"'] as $tail) {
                    foreach (['', 'w ', '('] as $lead) {
                        $out[] = $host($lead . $quote . $tail) . "\n";
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @return array<string>
     */
    private static function difference(string $source): array
    {
        $found = [];
        $expected = self::straightened(Carve::render($source, ...Opts::render(['smartTypography' => true])));
        $actual = self::html($source);
        if ($actual !== $expected) {
            $found[] = json_encode($source) . "\n" . $actual . "\n" . $expected;
        }
        $exporter = new PlainTextExporter();
        $exported = $exporter->export(Carve::parse($source), Opts::of(['extensions' => [self::straight()]]))->output;
        $plain = self::text($exporter->export(Carve::parse($source))->output);
        if ($exported !== $plain) {
            $found[] = 'plain ' . json_encode($source) . "\n" . $exported . "\n" . $plain;
        }

        return $found;
    }

    private static function text(string $value): string
    {
        return str_replace(['“', '”', '‘', '’'], ['"', '"', "'", "'"], $value);
    }

    /**
     * The default render with each curly quote written straight: escaped inside an attribute, as is in text.
     */
    private static function straightened(string $html): string
    {
        return (string)preg_replace_callback(
            '/(="[^"]*")|([^=]+|=)/u',
            static fn (array $m): string => ($m[1] ?? '') === ''
                ? self::text($m[0])
                : str_replace(['“', '”', '‘', '’'], ['&quot;', '&quot;', '&apos;', '&apos;'], $m[1]),
            $html,
        );
    }
}
