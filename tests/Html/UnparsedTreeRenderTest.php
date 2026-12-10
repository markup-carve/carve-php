<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-188: a tree with no parse behind it is resolved again with the render options, on its readonly nodes. The
 * expected HTML is the engine path's on typed-api 2789ec19, or CC-2826's for the source line of an unexpanded use.
 */
final class UnparsedTreeRenderTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null, 2: string, 3: int}>
     */
    public static function cases(): array
    {
        $notes = <<<'HTML'
            <section role="doc-endnotes" aria-label="Footnotes">
              <hr>
              <ol>
                <li id="fn1">
                  <p>%s<a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a></p>
                </li>
              </ol>
            </section>
            HTML;

        return [
            // A heading without an id under `headingIds: off` takes no id a note would have to step around.
            'stale heading id' => [
                "# fn1\n\na[^x]\n\n[^x]: n\n",
                new Options(headingIds: HeadingIds::Off),
                "<section>\n  <h1>fn1</h1>\n  <p>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                    . "</section>\n" . sprintf($notes, 'n'),
                0,
            ],
            // C2-H-165: the caption of an unexpanded include keeps its number when a profile degrades it.
            'include caption number' => [
                "{table}\n{{ data/plans.csv @code:csv }}\n^ Table #: Plans\n",
                new Options(profile: RenderProfile::Comment),
                "<p>{{ data/plans.csv @code:csv }}</p>\n<p>Table 1: Plans</p>",
                1,
            ],
            // The engine takes no id of an unexpanded include, so neither a heading nor a note steps around it.
            'include id and heading' => [
                "{#foo}\n{{ missing.txt }}\n\n# foo\n",
                null,
                "<p>{{ missing.txt }}</p>\n<section id=\"foo\">\n  <h1>foo</h1>\n</section>",
                1,
            ],
            'include id and note' => [
                "{#fn1}\n{{ missing.txt }}\n\na[^x]\n\n[^x]: n\n",
                null,
                "<p>{{ missing.txt }}</p>\n<p>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                    . sprintf($notes, 'n'),
                1,
            ],
            // C2-N-091: a heading id is derived from the text of the copy.
            'snippet uses' => [
                "{\$v}: X *y*\n\n# T {{ \$v }}\n\nA {{ \$v }} and {{ \$nope }}.\n\n{{ \$v }}\n\n# T X y\n",
                null,
                "<section id=\"T-X-y\">\n  <h1>T X <strong>y</strong></h1>\n"
                    . "  <p>A X <strong>y</strong> and {{ \$nope }}.</p>\n  <p>X <strong>y</strong></p>\n</section>\n"
                    . "<section id=\"T-X-y-2\">\n  <h1>T X y</h1>\n</section>",
                1,
            ],
            // C2-X-032: a leaf's label and a core inline extension's content are walked for the resolve.
            'leaf and inline extensions' => [
                ":f[%%] and x\n\n::a[x *y*]{}\n",
                null,
                "<p><span class=\"ext-f\">%%</span> and x</p>\n<div class=\"ext-a\">x <strong>y</strong></div>",
                0,
            ],
            'references and notes' => [
                "# Intro\n\nSee [the intro][], #Intro and [^a].\n\n[the intro]: https://e.com \"T\"\n[^a]: Note.\n",
                null,
                "<section id=\"Intro\">\n  <h1>Intro</h1>\n  <p>See <a href=\"https://e.com\" title=\"T\">the intro</a>, "
                    . '<span class="tag"><strong>#Intro</strong></span> and '
                    . "<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a>.</p>\n</section>\n"
                    . sprintf($notes, 'Note.'),
                0,
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testDecodedTreeRendersFromReadonlyNodes(string $source, ?Options $options, string $html, int $entries): void
    {
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));

        $this->assertSame($html, (new ReadonlyHtml())->html($tree, $options));
        $this->assertSame($html, Carve::render($tree, $options));
        $result = Carve::renderWithDiagnostics($tree, $options);
        $this->assertSame($html, $result->html);
        $this->assertCount($entries, $result->diagnostics);
    }

    /**
     * C2-H-214, CC-2826: the paragraph of a block use carries the use's line, expanded or not. With losses reported,
     * the unresolved use keeps the engine path, which writes no line for it on a decoded tree.
     */
    public function testUnexpandedSnippetUseKeepsItsLine(): void
    {
        $source = "{\$v .c}: 1\n\nA {{ \$v }}.\n\n{{ \$v }}\n\n{{ \$nope }}\n";
        $options = new Options(sourceLines: true);
        $html = "<p data-source-line=\"3\">A <span class=\"c\">1</span>.</p>\n<p class=\"c\" data-source-line=\"5\">1</p>\n"
            . '<p data-source-line="7">{{ $nope }}</p>';
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));

        $this->assertSame($html, Carve::render($tree, $options));
        $this->assertSame($html, Carve::render(Carve::parse($source), $options));
    }

    /**
     * A `parse()` result renders the same: the readonly path of a parsed tree took the include's id too.
     */
    #[DataProvider('cases')]
    public function testParsedTreeRendersAlike(string $source, ?Options $options, string $html, int $entries): void
    {
        $this->assertSame($html, Carve::render(Carve::parse($source), $options));
        $this->assertSame($html, Carve::render($source, $options));
    }
}
