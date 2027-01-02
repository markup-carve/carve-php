<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiffRendererTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function stagedCases(): array
    {
        $out = [];
        $files = [
            'diff-render-6274.json',
            'diff-render-7046.json',
            'diff-render-7953.json',
            'diff-render-7964.json',
            'diff-render-7965.json',
            'diff-render-7966.json',
            'diff-render-rdiff6.json',
        ];
        foreach ($files as $file) {
            $source = file_get_contents(__DIR__ . '/' . $file);
            self::assertIsString($source);
            foreach (json_decode($source, true, 512, JSON_THROW_ON_ERROR)['cases'] as $case) {
                $out[$case['id']] = [$case['before'], $case['after'], $case['options'], $case['expected']['html']];
            }
        }

        return $out;
    }

    /**
     * @param string $before
     * @param string $after
     * @param array<string, mixed> $options
     * @param string $html
     */
    #[DataProvider('stagedCases')]
    public function testStagedCase(string $before, string $after, array $options, string $html): void
    {
        self::assertSame($html, Carve::renderDiff(Carve::parse($before), Carve::parse($after), Opts::of($options)));
    }

    public function testDeletedLaterAdmonitionKeepsDocumentId(): void
    {
        $before = "::: note \"A\"\nA.\n:::\n\n::: note \"B\"\nB.\n:::\n";
        $after = str_replace("B.\n", "C.\n", $before);
        $html = Carve::renderDiff(Carve::parse($before), Carve::parse($after));
        self::assertStringContainsString(
            '<del class="carve-diff">' . "\n" . '  <aside class="admonition note" aria-labelledby="adm-2">',
            $html,
        );
        self::assertStringContainsString('<p class="admonition-title">B</p>', $html);
    }

    public function testDeletedLaterAdmonitionInsideQuoteKeepsDocumentId(): void
    {
        $before = "> ::: note \"A\"\n> A.\n> :::\n\n> ::: note \"B\"\n> B.\n> :::\n";
        $after = str_replace("B.\n", "C.\n", $before);
        $html = Carve::renderDiff(Carve::parse($before), Carve::parse($after));
        self::assertStringContainsString('aria-labelledby="adm-2"', $html);
        self::assertStringNotContainsString('aria-labelledby="adm-1"' . "\n" . '      <p class="admonition-title">B</p>', $html);
    }

    public function testTitleIdAllocationDoesNotInvokeHostCodeRenderer(): void
    {
        $before = Carve::parse("::: note \"A\"\nA\n:::\n\n```\nx\n```\n");
        $after = Carve::parse("::: note \"A\"\nB\n:::\n\n```\nx\n```\n");
        $calls = 0;
        $options = Opts::of([

            'codeBlockRenderer' => static function () use (&$calls): string {
                return '<b>' . ++$calls . '</b>';
            },
        ]);
        Carve::renderDiff($before, $after, $options);
        self::assertSame(2, $calls);
    }

    public function testAnInsertedCodeBlockIsRenderedOnce(): void
    {
        $calls = 0;
        $options = Opts::of([
            'codeBlockRenderer' => static function () use (&$calls): string {
                $calls++;

                return '<pre id="sample-' . $calls . '">Sample ' . $calls . '</pre>';
            },
        ]);
        $html = Carve::renderDiff(Carve::parse(''), Carve::parse("```php\nprint 1;\n```\n"), $options);
        self::assertSame("<ins class=\"carve-diff\">\n  <pre id=\"sample-1\">Sample 1</pre>\n</ins>", $html);
        self::assertSame(1, $calls);
    }

    public function testSiblingStructures(): void
    {
        $pairs = [
            ["- a\n  - old\n", "- a\n  - new\n", '<li><del class="carve-diff">old</del>', '<ins class="carve-diff">new</ins></li>'],
            ["|= H |\n| a |\n", "|= H |\n", '<td><del class="carve-diff">a</del></td>', '<tbody>'],
            [
                ":: Term\n: Definition old\n", ":: Term\n: Definition new\n",
                '<dd>Definition <del class="carve-diff">old</del><ins class="carve-diff">new</ins></dd>', '<dl>',
            ],
            [
                "| a |\n  ^ Old\n", "| a |\n  ^ New\n",
                '<caption><del class="carve-diff">Old</del><ins class="carve-diff">New</ins></caption>', '<table>',
            ],
            [
                "[x][id]\n\n[id]: https://old.test\n", "[x][id]\n\n[id]: https://new.test\n",
                '<del class="carve-diff"><a href="https://old.test">x</a></del>',
                '<ins class="carve-diff"><a href="https://new.test">x</a></ins>',
            ],
        ];
        foreach ($pairs as [$old, $next, $first, $second]) {
            $html = Carve::renderDiff(Carve::parse($old), Carve::parse($next));
            self::assertStringContainsString($first, $html);
            self::assertStringContainsString($second, $html);
        }
    }

    public function testDeletedHostHtmlIsEscaped(): void
    {
        $html = Carve::renderDiff(
            Carve::parse("```\nold\n```\n"),
            Carve::parse(''),
            Opts::of(['codeBlockRenderer' => static fn (): string => '<b>host</b>']),
        );
        self::assertStringContainsString('&lt;b&gt;host&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>host</b>', $html);
    }

    public function testGeneratedHostIdsAndLinksStayPaired(): void
    {
        $parseOptions = ['extensions' => [Details::bundle()]];
        $options = $parseOptions + [
            'renderers' => [
                'carve.details' => static function ($node, $host): OutputNode {
                    $id = $host->nextId('box');

                    return new Element('a', [new Attribute('id', $id), new Attribute('href', '#' . $id)], [new Text('box')]);
                },
            ],
        ];
        $html = Carve::renderDiff(
            Carve::parse('', Opts::of($parseOptions)),
            Carve::parse("::: details\nx\n:::\n\n::: details\ny\n:::\n", Opts::of($parseOptions)),
            Opts::of($options),
        );
        self::assertSame(1, substr_count($html, 'id="box-1" href="#box-1"'));
        self::assertSame(1, substr_count($html, 'id="box-2" href="#box-2"'));
    }

    public function testInsertedHeadingOwnsFollowingBlock(): void
    {
        $html = Carve::renderDiff(Carve::parse("# A\n\nX\n"), Carve::parse("# A\n\n# B\n\nX\n"));
        self::assertStringContainsString("</section>\n<section id=\"B\">", $html);
        self::assertStringContainsString("  </ins>\n  <p>X</p>\n</section>", $html);
    }

    public function testUnchangedHostBlockStaysUnmarked(): void
    {
        $options = ['codeBlockRenderer' => static fn (): string => '<b>highlight</b>'];
        $html = Carve::renderDiff(
            Carve::parse("```\ncode\n```\n\nOld.\n"),
            Carve::parse("```\ncode\n```\n\nNew.\n"),
            Opts::of($options),
        );
        self::assertSame(1, substr_count($html, '<b>highlight</b>'));
        self::assertStringNotContainsString('&lt;b&gt;highlight&lt;/b&gt;', $html);
    }

    /**
     * C2-H-219, C2-H-222: a fragment keeps the resolution of its whole tree, as `render(after)` writes it.
     */
    public function testFragmentsKeepTheResolutionOfTheirTree(): void
    {
        $notes = "One[^a] and two[^b].\n\nOld text[^b] here.\n\n[^a]: Note A.\n\n[^b]: Note B.\n";
        $html = Carve::renderDiff(Carve::parse($notes), Carve::parse(str_replace('Old', 'New', $notes)));
        self::assertStringContainsString(
            ' text<a id="fnref2-2" href="#fn2" role="doc-noteref"><sup>2</sup></a> here.',
            $html,
        );

        $figure = "{#sun}\n![Sun](sun.png)\n^ Figure #: Sun\n";
        $html = Carve::renderDiff(Carve::parse($figure), Carve::parse($figure . "\n{#moon}\n![Moon](moon.png)\n^ Figure #: Moon\n"));
        self::assertStringContainsString('<figcaption>Figure 2: Moon</figcaption>', $html);

        $link = "# Café\n\nOld [Café][]\n";
        $html = Carve::renderDiff(Carve::parse($link), Carve::parse(str_replace('Old', 'New', $link)));
        self::assertStringContainsString('<ins class="carve-diff">New</ins> <a href="#Café">Café</a>', $html);
    }

    /**
     * C2-H-219, C2-H-096: a cross-reference in a changed block names a target outside that block by its text, the
     * old tree's target for a deleted block.
     */
    public function testCrossReferenceInChangedBlockWritesTargetText(): void
    {
        $html = Carve::renderDiff(Carve::parse("> q\n"), Carve::parse("{#e1}\n$$`E=mc^2`\n^ Equation #: Mass\n\nSee </#e1>.\n"));
        self::assertSame(<<<'HTML'
            <del class="carve-diff">
              <blockquote><p>q</p></blockquote>
            </del>
            <ins class="carve-diff">
              <figure id="e1">
                <p><span class="math display" role="math">\[E=mc^2\]</span></p>
                <figcaption>Equation 1: Mass</figcaption>
              </figure>
            </ins>
            <ins class="carve-diff">
              <p>See <a href="#e1">Equation 1</a>.</p>
            </ins>
            HTML, $html);

        $tables = "{#t0}\n| a |\n^ Table #: First\n\n{#t1}\n| b |\n^ Table #: Second\n";
        $html = Carve::renderDiff(Carve::parse($tables . "\nSee </#t1>.\n"), Carve::parse($tables));
        self::assertStringContainsString("<del class=\"carve-diff\">\n  <p>See <a href=\"#t1\">Table 2</a>.</p>\n</del>", $html);

        $heading = "# Title Here\n\n";
        $html = Carve::renderDiff(Carve::parse($heading . "See </#Title-Here>.\n"), Carve::parse($heading . "Look at </#Title-Here>.\n"));
        self::assertStringContainsString(
            '<ins class="carve-diff">Look</ins> <ins class="carve-diff">at </ins><a href="#Title-Here">Title Here</a>.',
            $html,
        );
    }

    /**
     * C2-H-219: a code block keeps its content when the diff indents it into a section or a quote.
     */
    public function testIndentedCodeBlockKeepsItsContent(): void
    {
        $code = "```\nx\n  y\n```\n";
        $html = Carve::renderDiff(Carve::parse("# H\n\nold\n\n" . $code), Carve::parse("# H\n\nnew\n\n" . $code));
        self::assertSame(<<<'HTML'
            <section id="H">
              <h1>H</h1>
              <p><del class="carve-diff">old</del><ins class="carve-diff">new</ins></p>
              <pre><code>x
              y
            </code></pre>
            </section>
            HTML, $html);

        $html = Carve::renderDiff(Carve::parse("> ```\n> x\n> ```\n> a\n"), Carve::parse("> ```\n> x\n> ```\n> b\n"));
        self::assertStringContainsString("<blockquote>\n  <pre><code>x\n</code></pre>\n", $html);
    }

    public function testDeletedFootnoteEscapesHostHtml(): void
    {
        $options = ['codeBlockRenderer' => static fn (): string => '<img src=x onerror=alert(1)>'];
        $html = Carve::renderDiff(
            Carve::parse("A[^x]\n\n[^x]: Note\n    ```\n    old\n    ```\n"),
            Carve::parse("A[^x]\n\n[^x]: Safe\n"),
            Opts::of($options),
        );
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
    }
}
