<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-163: under `comment` a link whose destination is denied is written as the plain text of its children.
 */
final class RefusedCommentLinkTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusedLinks(): iterable
    {
        yield 'marks' => ['[x *y*](javascript:1) z', 'x y z', 'x y z'];
        yield 'notes' => ["[a[^n] ^[note]](javascript:1)\n\n[^n]: N", 'a[^n\] note', 'a[^n] note'];
        yield 'reference' => ["[x *y*][r] z\n\n[r]: javascript:1", 'x y z', 'x y z'];
        yield 'tooltip' => ['[x](javascript:1 "t") z', 'x z', 'x z'];
        yield 'empty' => ['a[](javascript:1)b', 'ab', 'ab'];
        yield 'URL' => ['[https://example.com](javascript:1)', 'https\://example.com', 'https://example.com'];
        yield 'URL in a mark' => [
            '*[https://example.com](javascript:1)* https://e.org',
            '**https\://example.com** https\://e.org',
            "\e[1mhttps://example.com\e[0m https://e.org",
        ];

        yield 'URL in a code span' => ['[`https://example.com`](javascript:1)', 'https\://example.com', 'https://example.com'];
        yield 'underscores of two links' => ['[_a](javascript:1)[b_](javascript:1)', '\_ab\_', '_ab_'];
        yield 'entity across the edge' => ['[a &](javascript:1)copy;', 'a \&copy;', 'a &copy;'];
        yield 'block marker' => ['[# a](javascript:1)', '\# a', '# a'];
    }

    #[DataProvider('refusedLinks')]
    public function testRefusedLinkIsItsText(string $source, string $markdown, string $ansi): void
    {
        $tree = Carve::parse($source);
        $options = Opts::of(['profile' => 'comment']);
        $exports = [[new MarkdownExporter(), $markdown], [new AnsiExporter(), $ansi]];
        foreach ($exports as [$exporter, $expected]) {
            $result = $exporter->export($tree, $options);
            self::assertSame($expected . "\n", $result->output);
            self::assertContains('destination-denied', $result->codes());
        }
    }

    /**
     * `**a.**b` does not close its strong, so the run before the text needs the HTML element.
     */
    public function testMarkBeforeRefusedLinkStaysAMark(): void
    {
        $options = Opts::of(['profile' => 'comment']);
        foreach (['*a.*[b](javascript:1)', '*a.*[](javascript:1)b'] as $source) {
            self::assertSame("<strong>a.</strong>b\n", Carve::writeTo('markdown', Carve::parse($source), $options));
        }
    }

    public function testMarksAroundAnEmptyRefusedLinkStayApart(): void
    {
        $tree = static fn (string $source) => Carve::writeTo('markdown', Carve::parse($source), Opts::of(['profile' => 'comment']));
        self::assertSame("**a**<strong>b</strong>\n", $tree('*a*[](javascript:1)*b*'));
    }

    public function testRefusedLinksAreReportedInOrder(): void
    {
        $source = '*[a](javascript:1)*[b](javascript:2) /x [c](javascript:3)/';
        $result = (new MarkdownExporter())->export(Carve::parse($source), Opts::of(['profile' => 'comment']));
        $paths = array_map(static fn (Diagnostic $diagnostic): ?string => $diagnostic->path, $result->diagnostics);
        self::assertSame(['/children/0/children/0/children/0', '/children/0/children/1', '/children/0/children/3/children/1'], $paths);
    }

    public function testOtherLinksStayAsTheyWere(): void
    {
        $refused = Carve::parse('[x *y*](javascript:1) z');
        $nested = Carve::parse('[a [x *y*](javascript:1) b](https://e.org)');
        $comment = Opts::of(['profile' => 'comment']);
        self::assertSame("[a x **y** b](https://e.org)\n", Carve::writeTo('markdown', $nested, $comment));
        foreach (['full', 'article'] as $profile) {
            $options = Opts::of(['profile' => $profile]);
            self::assertSame("[x **y**]() z\n", Carve::writeTo('markdown', $refused, $options));
            self::assertStringContainsString("\e[2m ()\e[0m z", Carve::writeTo('ansi', $refused, $options));
        }
    }
}
