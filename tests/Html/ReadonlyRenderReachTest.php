<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Shapes the readonly renderer writes where it used to take the engine path. The expected HTML is the engine path's on
 * typed-api 8d0714b0.
 */
final class ReadonlyRenderReachTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Options|null, 2: string}>
     */
    public static function sources(): array
    {
        return [
            // C2-H-165: a degraded block writes the text of a use's copy.
            'use in a degraded table' => [
                "{\$v}: X *y*\n\n| {{ \$v }} | b |\n",
                new Options(profile: RenderProfile::Comment),
                '<p>X y | b</p>',
            ],
            // C2-H-069: a comment in a line writes nothing.
            'comment in a verse line' => [
                "- ::: |\n  a\n%% c\nb\n",
                null,
                "<ul>\n  <li>\n    <div class=\"line-block\">\n      <p>a<br>\nb</p>\n    </div>\n  </li>\n</ul>",
            ],
            // C2-X-032: a heading id is derived through a core inline extension's content.
            'use in an index entry of a heading' => [
                "{\$v}: 2.4.0\n\n# Upgrade :index[{{ \$v }}]\n",
                null,
                "<section id=\"Upgrade\">\n  <h1>Upgrade <span class=\"ext-index\">2.4.0</span></h1>\n</section>",
            ],
            // C2-H-214: a block use in a container is laid out as the paragraph of its copy.
            'block use alone in a quote' => [
                "{\$v}: X\n\n> {{ \$v }}\n",
                null,
                '<blockquote><p>X</p></blockquote>',
            ],
            'block use in a tight task item' => [
                "{\$v}{.c}: X *y*\n\n- [ ] {{ \$v }}\n- b\n",
                null,
                "<ul class=\"task-list\">\n  <li class=\"task\" style=\"list-style: none\"><input type=\"checkbox\" disabled"
                    . " aria-label=\"X y\"> <p class=\"c\">X <strong>y</strong></p></li>\n  <li>b</li>\n</ul>",
            ],
            'block use last in a note' => [
                "{\$v}: X\n\n[^m]\n\n[^m]: {{ \$v }}\n",
                null,
                "<p><a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n<section role=\"doc-endnotes\""
                    . " aria-label=\"Footnotes\">\n  <hr>\n  <ol>\n    <li id=\"fn1\">\n      <p>X<a href=\"#fnref1\" role=\"doc-backlink\""
                    . " aria-label=\"Back to reference\">\u{21a9}</a></p>\n    </li>\n  </ol>\n</section>",
            ],
            'block use in a quote under a profile' => [
                "{\$v}: X\n\n> {.k}\n> {{ \$v }}\n",
                new Options(profile: RenderProfile::Minimal),
                '<p>&gt; {.k} X</p>',
            ],
            // C2-N-092, C2-H-202: each copy of a note mark is a mark of its own, numbered where the copy stands.
            'note mark in a snippet copy' => [
                "{\$s}: x[^n]\n\n[^m] {{ \$s }} and {{ \$s }}.\n\n[^n]: N\n\n[^m]: M\n",
                null,
                implode("\n", [
                    '<p><a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a> x<a id="fnref2" href="#fn2"'
                        . ' role="doc-noteref"><sup>2</sup></a> and x<a id="fnref2-2" href="#fn2" role="doc-noteref"><sup>2</sup></a>.</p>',
                    '<section role="doc-endnotes" aria-label="Footnotes">',
                    '  <hr>',
                    '  <ol>',
                    '    <li id="fn1">',
                    "      <p>M<a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">\u{21a9}</a></p>",
                    '    </li>',
                    '    <li id="fn2">',
                    "      <p>N<a href=\"#fnref2\" role=\"doc-backlink\" aria-label=\"Back to reference 1\">\u{21a9}<sup>1</sup></a>"
                        . " <a href=\"#fnref2-2\" role=\"doc-backlink\" aria-label=\"Back to reference 2\">\u{21a9}<sup>2</sup></a></p>",
                    '    </li>',
                    '  </ol>',
                    '</section>',
                ]),
            ],
        ];
    }

    /**
     * A parsed and a decoded tree take the expanded view too, and so does a render that reports losses: a loss on a
     * copy names the definition's node, as the engine reports it. A refused use takes the engine path, which reports it
     * where its expansion pass leaves it.
     */
    public function testNoteMarksInCopiesRenderTreesFromReadonlyNodes(): void
    {
        $source = "{\$s}: [^n]\n\n{{ \$s }} and {{ \$s }}.\n\n[^n]: Note\n";
        $html = Carve::render($source);
        $tree = Carve::parse($source);

        $this->assertStringContainsString('<a id="fnref1-2" href="#fn1" role="doc-noteref">', $html);
        $this->assertSame($html, (new ReadonlyHtml())->html($tree, null));
        $this->assertSame($html, (new ReadonlyHtml())->html(Carve::decodeTree(Carve::encodeTree($tree)), null));
        $result = (new ReadonlyHtml())->result($tree, null);
        $this->assertSame($html, $result?->html);
        $this->assertSame([], $result->diagnostics);
        $this->assertSame($html, (new ReadonlyHtml())->ofSource($source, null, true)?->html);
        $comment = new Options(profile: RenderProfile::Comment);
        $this->assertSame(
            EngineOracleFixture::load('ReadonlyRenderReachTest/results')[$source],
            json_decode(json_encode((new ReadonlyHtml())->result($tree, $comment), JSON_THROW_ON_ERROR), true),
        );
        $this->assertNull((new ReadonlyHtml())->ofSource($source . "\n{{ \$u }}\n", null, true));
    }

    /**
     * C2-H-132: under a profile that degrades note marks, the loss on each copy names the definition's mark, and a mark
     * the expansion kept is located in the authored tree.
     */
    public function testLossesOnCopiesNameTheAuthoredNodes(): void
    {
        $source = "{\$s}: x[^n] y\n\n{{ \$s }} [^m] {{ \$s }}.\n\n[^n]: Note\n";
        $options = new Options(profile: RenderProfile::Comment);
        $result = (new ReadonlyHtml())->ofSource($source, $options, true);

        $this->assertNotNull($result);
        $this->assertSame(
            EngineOracleFixture::load('ReadonlyRenderReachTest/results')[$source],
            json_decode(json_encode($result, JSON_THROW_ON_ERROR), true),
        );
        $this->assertSame(
            ['/children/0', '/children/0/children/1', '/children/1/children/2', '/children/0/children/1'],
            array_map(static fn ($entry): string => $entry->path, array_slice($result->diagnostics, 0, 4)),
        );
    }

    /**
     * Under the full profile the source is parsed without positions first; a loss on a copy still names its range.
     */
    public function testALossOnACopyUnderTheFullProfileNamesItsRange(): void
    {
        $source = "{\$s}: [^n] [bad](javascript:alert(1))\n\n{{ \$s }}\n\n[^n]: N\n";
        $result = (new ReadonlyHtml())->ofSource($source, null, true);

        $this->assertNotNull($result);
        $this->assertSame(
            EngineOracleFixture::load('ReadonlyRenderReachTest/results')[$source],
            json_decode(json_encode($result, JSON_THROW_ON_ERROR), true),
        );
        $this->assertSame(17, $result->diagnostics[0]->range?->startOffset);
    }

    #[DataProvider('sources')]
    public function testSourceRendersFromReadonlyNodes(string $source, ?Options $options, string $html): void
    {
        $this->assertSame($html, (new ReadonlyHtml())->ofSource($source, $options, false)?->html);
        $this->assertSame($html, Carve::render($source, $options));
    }

    /**
     * C2-H-069: under a profile that keeps line blocks, a comment in a line writes nothing and takes its line break.
     */
    public function testACommentInAVerseLineUnderAProfileRendersFromReadonlyNodes(): void
    {
        $source = "- ::: |\n  a\n%% c\nb";
        $options = new Options(profile: RenderProfile::Article);
        $result = (new ReadonlyHtml())->ofSource($source, $options, true);
        $html = "<ul>\n  <li>\n    <div class=\"line-block\">\n      <p>a<br>\nb</p>\n    </div>\n  </li>\n</ul>";

        $this->assertSame($html, $result?->html);
        $this->assertSame(['unclosed-container-fence'], array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics));
    }

    /**
     * A tree has no source, so no profile length limit applies to it, as on the engine path; the heading degrades
     * (C2-H-165).
     */
    public function testATreePastTheProfileLengthRendersFromReadonlyNodes(): void
    {
        $source = str_repeat('word ', 2100) . "\n\n= H\n";
        $options = new Options(profile: RenderProfile::Minimal);
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));

        $html = (new ReadonlyHtml())->html($tree, $options);
        $this->assertNotNull($html);
        $this->assertSame('<p>' . rtrim(str_repeat('word ', 2100)) . "</p>\n<p># H</p>", $html);
        $this->assertSame($html, Carve::render($tree, $options));
    }

    /**
     * C2-H-019: a paragraph among the document's own blocks that a profile empties writes nothing; its degraded link
     * is still reported (CC-329).
     */
    public function testAnEmptiedDocumentParagraphWritesNothingFromReadonlyNodes(): void
    {
        $source = "a\n\n[](/u)\n\n= H\n";
        $options = new Options(profile: RenderProfile::Minimal);

        $result = (new ReadonlyHtml())->ofSource($source, $options, true);
        $this->assertNotNull($result);
        $this->assertSame("<p>a</p>\n<p># H</p>", $result->html);
        $this->assertSame(
            [['profile-construct-degraded', '/children/1/children/0'], ['profile-construct-degraded', '/children/2']],
            array_map(static fn ($d): array => [$d->code->value, (string)$d->path], $result->diagnostics),
        );
    }

    /**
     * C2-H-019, C2-H-165: a paragraph of only comments writes nothing, and with losses reported each comment the
     * profile does not allow is reported where the paragraph stood, before the losses of later blocks.
     */
    public function testCommentOnlyParagraphsReportTheirCommentsFromReadonlyNodes(): void
    {
        $source = "p1\n\n{%%}\n{%%}\n\np2 {%%}\n";
        $options = new Options(profile: RenderProfile::Comment);

        $result = (new ReadonlyHtml())->ofSource($source, $options, true);
        $this->assertNotNull($result);
        $this->assertSame("<p>p1</p>\n<p>p2 </p>", $result->html);
        $this->assertSame(
            [
                ['profile-construct-degraded', '/children/1/children/0'],
                ['profile-construct-degraded', '/children/1/children/2'],
                ['profile-construct-degraded', '/children/2/children/1'],
            ],
            array_map(static fn ($d): array => [$d->code->value, (string)$d->path], $result->diagnostics),
        );
    }
}
