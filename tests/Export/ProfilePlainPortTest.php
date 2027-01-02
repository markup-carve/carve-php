<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 profile effect restored by carve#7064.
 */
final class ProfilePlainPortTest extends TestCase
{
    public function testMinimalProfileDegradesImagesInPlainExport(): void
    {
        // 0.1 test: carve-rs 0.1.14 tests/profiles.rs::applies_to_non_html_renderers_too.
        $tree = Carve::parse('![a](x.png)');
        $exporter = new PlainTextExporter();
        self::assertSame("[img: a]\n", $exporter->export($tree, Opts::of(['profile' => 'minimal']))->output);
        self::assertSame(['profile-construct-degraded'], $exporter->export($tree, Opts::of(['profile' => 'minimal']))->codes());
        self::assertSame("a\n", Carve::writeTo('plain', $tree, Opts::of(['profile' => 'full'])));
        self::assertSame("[img: a\\]\n", Carve::writeTo('markdown', $tree, Opts::of(['profile' => 'minimal'])));
    }

    public function testProfileKeepsSilentDefinitionsSilent(): void
    {
        $source = "Text[^x].\n\n[^x]: note\n";
        self::assertSame("Text[^x].\n", Carve::writeTo('plain', Carve::parse($source), Opts::of(['profile' => 'minimal'])));
    }

    public function testDegradedTableUsesTextLineBreaks(): void
    {
        $source = "|= A |= B |\n| 1 | 2 |";
        self::assertSame("A | B\n1 | 2\n", Carve::writeTo('plain', Carve::parse($source), Opts::of(['profile' => 'minimal'])));
        $markdown = Carve::writeTo('markdown', Carve::parse($source), Opts::of(['profile' => 'minimal']));
        self::assertSame("A | B\\\n1 | 2\n", $markdown);
        self::assertSame("<p>A | B<br>\n1 | 2</p>", Carve::render($markdown));
    }

    public function testDegradedCrossReferenceKeepsResolvedLabel(): void
    {
        $source = "{#foo}\n= Different title\n\nSee </#foo>.";
        self::assertSame(
            "# Different title\n\nSee Different title.\n",
            Carve::writeTo('plain', Carve::parse($source), Opts::of(['profile' => 'minimal'])),
        );
    }

    public function testSilentCommentStillReportsProfileLoss(): void
    {
        $tree = Carve::parse("{% secret %}\n");
        foreach ([new PlainTextExporter(), new MarkdownExporter()] as $exporter) {
            $result = $exporter->export($tree, Opts::of(['profile' => 'comment']));
            self::assertSame(['profile-construct-degraded'], $result->codes());
            self::assertSame('/children/0/children/0', $result->diagnostics[0]->path);
            try {
                $exporter->export($tree, Opts::of(['profile' => 'comment', 'strictLosses' => true]));
                self::fail('Expected strict export to report the degraded comment');
            } catch (CarveExportError) {
                // The silent paragraph still carries a loss.
            }
        }
    }

    public function testArticleProfileRetainsAllowedDefinitionLines(): void
    {
        $source = "*[HTML]: Hyper Text\n\n[unused]: https://example.com\n\nHTML is text.\n";
        $tree = Carve::parse($source);
        foreach ([new PlainTextExporter(), new MarkdownExporter()] as $exporter) {
            self::assertSame(
                $exporter->export($tree, Opts::of(['profile' => 'full']))->output,
                $exporter->export($tree, Opts::of(['profile' => 'article']))->output,
            );
        }
    }

    public function testRestrictiveProfilesSuppressAbbreviationDefinitions(): void
    {
        $tree = Carve::parse("*[B]: bee\n\nA B.");
        foreach (['comment', 'minimal'] as $profile) {
            foreach ([new PlainTextExporter(), new MarkdownExporter()] as $exporter) {
                $result = $exporter->export($tree, Opts::of(['profile' => $profile]));
                self::assertSame("A B.\n", $result->output);
                self::assertContains('profile-construct-degraded', $result->codes());
            }
        }
    }

    public function testUnusedAbbreviationDefinitionIsSilentWithoutLoss(): void
    {
        $tree = Carve::parse("*[B]: bee\n\nNo abbreviation.");
        foreach (['comment', 'minimal'] as $profile) {
            foreach ([new PlainTextExporter(), new MarkdownExporter()] as $exporter) {
                $result = $exporter->export($tree, Opts::of(['profile' => $profile, 'strictLosses' => true]));
                self::assertSame("No abbreviation.\n", $result->output);
                self::assertSame([], $result->codes());
            }
        }
    }

    public function testDegradedImageStaysInsideMarkdownLinkLabel(): void
    {
        $tree = Carve::parse('[![a](x.png)](https://e.com)');
        $markdown = Carve::writeTo('markdown', $tree, Opts::of(['profile' => 'comment']));
        self::assertSame('[\\[img: a\\]](https://e.com)' . "\n", $markdown);
        self::assertSame('<p><a href="https://e.com">[img: a]</a></p>', Carve::render($markdown));
    }

    public function testDegradedTextKeepsTheAutolinkEscape(): void
    {
        $expected = [
            '![x https://evil.example/a "q"](b.png)' => '[img: x https\\://evil.example/a "q"\]',
            '| a https://e.example | b |' => 'a https\\://e.example | b',
            "| a https:\x7f//e.example | b |" => 'a https\\://e.example | b',
            '| me@x.de | www.a.de |' => 'me<!---->@x.de | www\\.a.de',
        ];
        foreach ($expected as $source => $markdown) {
            self::assertSame($markdown . "\n", Carve::writeTo('markdown', Carve::parse($source), Opts::of(['profile' => 'comment'])));
        }
    }
}
