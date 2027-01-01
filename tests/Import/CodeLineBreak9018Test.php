<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#9018: a `<br>` is a line feed in `<pre>` (C2-M-030) and a space in a code span (C2-M-022, C2-M-045).
 */
final class CodeLineBreak9018Test extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function fixtures(): array
    {
        $json = (string)file_get_contents(dirname(__DIR__) . '/fixtures/import/html-code-line-break.json');
        $out = [];
        foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR) as $case) {
            $out[$case['id']] = [$case];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('fixtures')]
    public function testSpecFixture(array $case): void
    {
        $result = Carve::importDocument($case['input']);
        $expected = $case['expected'];
        self::assertSame(Corpus::sorted($expected['tree']), Corpus::sorted(ImportTree::array($result)));
        self::assertSame($expected['carve'], $result->source);
        if ($expected['lossesComplete']) {
            self::assertSame($expected['losses'], array_map(
                static fn (Diagnostic $d): array => ['code' => $d->code->value, 'path' => (string)$d->path],
                $result->diagnostics,
            ));
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: array<string>}>
     */
    public static function blocks(): array
    {
        return [
            'at the start' => ['<pre><br>a</pre>', "\na\n"],
            'alone' => ['<pre><br></pre>', "\n"],
            'before a final line feed' => ["<pre>a<br>\n</pre>", "a\n\n"],
            'at several depths' => ['<pre>a<b>b<i>c<br>d</i><br></b>e</pre>', "abc\nd\ne\n"],
            // C2-M-030: the text beside the code is reported.
            'beside the code element' => ['<pre>x<br><code>a<br>b</code><br>y</pre>', "a\nb\n", ['import-structure-repaired']],
            'with an attribute' => ['<pre>a<br class="x">b</pre>', "a\nb\n"],
        ];
    }

    /**
     * @param string $html
     * @param string $value
     * @param array<string> $codes
     */
    #[DataProvider('blocks')]
    public function testABreakInACodeBlockIsALineFeed(string $html, string $value, array $codes = []): void
    {
        $result = Carve::importDocument($html);
        $block = ImportTree::array($result)['children'][0];
        self::assertSame(['code_block', $value], [$block['type'], $block['value']]);
        self::assertSame($codes, $result->codes());
    }

    public function testABreakInRawContentKeptInCode(): void
    {
        $html = '<pre>a<object>b<!--c--><br>d</object></pre><p><code>a<object>b<br>d</object></code></p>';
        $result = HtmlImporter::import($html, ['rawHtml' => true]);
        $children = ImportTree::array($result)['children'];
        self::assertSame("ab\nd\n", $children[0]['value']);
        self::assertSame('ab d', $children[1]['children'][0]['value']);
    }

    public function testRawContentIsStillReportedInDocumentOrder(): void
    {
        $result = Carve::importDocument('<pre>a<!--x--><br><b><object>b<br>c</object></b><br>d</pre>');
        self::assertSame("a\n\nd\n", ImportTree::array($result)['children'][0]['value']);
        self::assertSame(['#comment', 'object'], array_map(
            static fn (Diagnostic $d): ?string => $d->foreignType,
            $result->diagnostics,
        ));
    }

    public function testALongBrokenCodeBlockCostsLittleMoreThanLineFeeds(): void
    {
        $breaks = '<pre>' . str_repeat('let a = b + <br>', 8192) . '</pre>';
        $feeds = str_replace('<br>', "\n", $breaks);
        $excess = Linearity::excess(
            static fn () => Carve::importDocument($feeds),
            static fn () => Carve::importDocument($breaks),
            1,
            limit: 20.0,
        );
        self::assertLessThan(20.0, $excess);
    }

    public function testTheTimeOfABrokenCodeBlockGrowsLinearly(): void
    {
        $html = static fn (int $lines): string => '<pre>' . str_repeat('let a = b +<br>', $lines) . '</pre>';
        [$small, $large] = [$html(1000), $html(8000)];
        self::assertLessThan(Linearity::LIMIT, Linearity::excess(
            static fn () => Carve::importDocument($small),
            static fn () => Carve::importDocument($large),
            8,
        ));
    }
}
