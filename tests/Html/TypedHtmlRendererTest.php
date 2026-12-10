<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderMode;
use MarkupCarve\Carve\Generated\Option\Social;
use MarkupCarve\Carve\Generated\Option\SoftBreak;
use MarkupCarve\Carve\Generated\Option\UrlPolicy;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options as EngineOptions;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TypedHtmlRendererTest extends TestCase
{
    /**
     * Every clause case the readonly renderer takes writes the bytes of the engine renderer.
     */
    public function testClauseCasesMatchTheEngineRenderer(): void
    {
        $taken = 0;
        // Cases added after the engine outputs were recorded have no engine output to compare.
        $recorded = EngineOracleFixture::load('TypedHtmlRendererTest/clause-cases');
        foreach (Corpus::clauseCases() as $id => $case) {
            $known = array_key_exists('html ' . $id, $recorded) || array_key_exists('refusal ' . $id, $recorded);
            if (!$known || !is_string($case['input'] ?? null)) {
                continue;
            }
            try {
                [$options, $host] = Opts::render(Corpus::caseOptions($case));
                $doc = Carve::parse($case['input'], Opts::of(Corpus::parseOptions(Corpus::caseOptions($case))));
                $engineOptions = self::engineOptions($options);
            } catch (Throwable) {
                continue;
            }
            if ($host !== null) {
                continue;
            }
            try {
                $html = (new TypedHtmlRenderer($engineOptions))->render($doc);
            } catch (CarveOptionError $refused) {
                // A host callback the render refuses (C2-H-206) is refused on the engine path too.
                $taken++;
                self::assertSame($refused->getMessage(), $recorded['refusal ' . $id] ?? null, $id);

                continue;
            }
            // A parse resolved without the renderers this render registers is resolved again (C2-A-135, carve#8009).
            if ($html === null || (new ReadonlyHtml())->of($doc, $options, false) === null) {
                continue;
            }
            $taken++;
            self::assertSame($recorded['html ' . $id] ?? null, hash('sha256', $html), $id);
        }
        self::assertGreaterThan(500, $taken);
    }

    /**
     * renderWithDiagnostics() reads the readonly nodes of a document whose render loses nothing, and the engine path
     * reports every loss: the result equals the engine's for every clause case.
     */
    public function testRenderWithDiagnosticsMatchesTheEnginePath(): void
    {
        $readonly = 0;
        foreach (Corpus::clauseCases() as $id => $case) {
            if (!is_string($case['input'] ?? null)) {
                continue;
            }
            try {
                [$options, $host] = Opts::render(Corpus::caseOptions($case));
                $doc = Carve::parse($case['input'], Opts::of(Corpus::parseOptions(Corpus::caseOptions($case))));
            } catch (Throwable) {
                continue;
            }
            // Null: the engine refused the case, or the case came after the engine outputs were recorded.
            $engine = EngineOracleFixture::load('TypedHtmlRendererTest/clause-cases')['with diagnostics ' . $id] ?? null;
            if ($engine === null) {
                continue;
            }
            $result = Carve::renderWithDiagnostics($doc, $options, $host);
            self::assertSame($engine['result'], hash('sha256', (string)json_encode($result)), $id);
            $readonly += $host === null && $engine['diagnostics'] === 0 ? 1 : 0;
        }
        self::assertGreaterThan(1500, $readonly);
    }

    /**
     * C2-H-201: an abbreviation the parse left without its expansion, the derived text spent, is a loss the engine path
     * reports; under `strictLosses` the render fails as there.
     */
    public function testAnAbbreviationPastTheBudgetIsTheEnginePathsLoss(): void
    {
        $doc = Carve::parse('*[A]: ' . str_repeat('x', 2000) . "\n\n" . str_repeat('A ', 600) . "\n");

        self::assertNotNull((new TypedHtmlRenderer(self::engineOptions(null)))->render($doc));
        self::assertSame(['derived-text-budget'], array_map(
            static fn ($entry): string => $entry->code,
            Carve::renderWithDiagnostics($doc)->diagnostics,
        ));
        $this->expectException(CarveRenderError::class);
        Carve::render($doc, new Options(strictLosses: true));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pastTheBudget(): array
    {
        $heading = str_repeat('y', 1000);

        return [
            'cross-references' => ["{#h}\n# $heading\n\n" . str_repeat('</#h> ', 1001) . "\n"],
            'abbreviations after cross-references' => [
                '*[A]: ' . str_repeat('x', 1000) . "\n\n{#h}\n# $heading\n\n" . str_repeat('</#h> ', 600) . str_repeat('A ', 600) . "\n",
            ],
        ];
    }

    /**
     * C2-H-201: past the derived-text budget an abbreviation writes its term and a cross-reference its key, and the
     * first overrun is reported, from the readonly nodes as on the engine path.
     */
    #[DataProvider('pastTheBudget')]
    public function testDerivedTextPastTheBudgetIsReportedFromReadonlyNodes(string $source): void
    {
        $result = Carve::renderWithDiagnostics($source);

        self::assertNotNull((new ReadonlyHtml())->ofSource($source, null, true));
        self::assertSame(['derived-text-budget'], array_map(static fn ($entry): string => $entry->code, $result->diagnostics));
        $expected = EngineOracleFixture::load('TypedHtmlRendererTest/engine')['budget ' . $this->dataName()];
        self::assertSame($expected, hash('sha256', (string)json_encode($result)));
    }

    /**
     * C2-H-201 charges only the derived text a render writes, and an abbreviation inside an `abbr` span writes none:
     * a use whose expansion the parse's own budget dropped still takes its definition's (carve-php#6946).
     */
    public function testAnAbbreviationTheParseBudgetDroppedTakesItsDefinitionFromReadonlyNodes(): void
    {
        $source = '*[A]: ' . str_repeat('x', 1000) . "\n\n" . str_repeat('[A]{abbr=foo} ', 1001) . "A\n";
        $doc = Carve::parse($source);
        $expected = EngineOracleFixture::load('TypedHtmlRendererTest/engine')['abbreviation past the parse budget'];

        self::assertStringEndsWith('<abbr title="' . str_repeat('x', 1000) . '">A</abbr></p>', $expected);
        self::assertSame($expected, (new ReadonlyHtml())->ofSource($source, null, false)?->html);
        self::assertSame($expected, (new TypedHtmlRenderer(self::engineOptions(null)))->render($doc, false, true));
        self::assertSame($expected, Carve::render($doc, new Options(strictLosses: true)));
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        $prose = "# Title\n\nSome *strong* and _em_ with `code` and a [link](http://e.com \"T\").\n\n## Next\n\n"
            . "> quoted\n\n- a\n- b\n\n  more\n\n1) one\n2) two\n\n```php\n<?php\n```\n\n***\n\n"
            . "| a | b |\n|:--|--:|\n| 1 | [r] |\n\n[r]: /u \"D\"\n";

        return [
            'defaults' => [$prose, null],
            'no sections' => [$prose, new Options(sections: false)],
            'id prefix' => [$prose, new Options(idPrefix: 'p-')],
            'br breaks' => [$prose . "\nline\nnext\n", new Options(softBreak: SoftBreak::Br)],
            'plain typography' => [$prose . "\nit's \"so\" -- yes\n", new Options(smartTypography: false)],
            'unresolved' => ["[a][missing] [b][] [c]\n", null],
            'attributes' => [
                "{#top .lead}\n# Title {.h}\n\n{:de}\nText _em_{.x} `c`{#k} [l](http://e.com){rel=\"me x\" .a}\n\n"
                . "{dir=rtl}\n> quote\n\n{.l}\n- {.i} item\n\n{aligns=lr .t}\n| a | b |\n|---|---|\n| {.c} 1 | 2 |\n\n"
                . "[r][d]{lang=it}\n\n[d]: /u {.dc :fr}\n",
                null,
            ],
            'comments' => ["a {% c %} b\n\nx\n{% c %}\ny\n\n{% only %}\n\n%% block\n\n> {% q %}\n> text\n\n- {% i %}\\\n  item\n", null],
            'footnotes' => [
                "A[^a] b[^b]{#own} c^[inline [^a]] [l [^b]](http://e.com).\n\n[^a]: Note *a*.\n\n[^b]: First.\n\n"
                . "    > quoted\n\n[^unused]: Mentions [^c].\n\n[^c]: Only from an unused note.\n",
                new Options(idPrefix: 'p-'),
            ],
            'definition lists and rare inlines' => [
                ":: term *e*\n: one\n\n  two\n: [x]{abbr=\"A B\"} [q]{q cite=\"http://c\"} [t]{time=12:00 .c}\n\n"
                . "{.dl}\n:: t\n:\n\n$`a+b` $$`E=mc^2` <http://e.com> !`lit` !`l`{.c} {#crit#} a\\ b\n",
                null,
            ],
            'images' => [
                "An ![alt](i.png \"T\") and ![](j.png){.c} in text, [![in](i.png)](http://e.com), ![a][r], ![m][missing]{.u}.\n\n"
                . "- ![x](a.png) text\n- more\n\n[r]: /r.png {.d}\n",
                new Options(idPrefix: 'p-'),
            ],
            'divs and admonitions' => [
                "::: note\ninside *x*\n:::\n\n::: {.box}\ndiv\n:::\n\n::: my-div Title [^a]\n- a\n:::\n\n"
                . "{aria-label=\"L\"}\n::: tip Titled\nbody\n:::\n\n::: bibliography\n:::\n\n[^a]: Note.\n",
                null,
            ],
            'raw html and frontmatter' => [
                "---\ntitle: x\n---\n\n```=html{.x}\n<i>y</i>\n```\n\ntext `<b>x</b>`{=html} more [^n]\n\n"
                . "[^n]: ```=html\n    <hr>\n    ```\n",
                null,
            ],
            'raw html written as it is' => ["```=html\n<b>x</b>\n```\n\na `<i>y</i>`{=html} b\n", new Options(rawHtml: true)],
            'titled admonitions' => [
                "::: note \"Title *x*\"\nbody [^a]\n:::\n\n{#adm-1}\n::: tip \"Taken id\"\nb\n:::\n\n"
                . "[^a]: ::: warning \"In a note\"\n    w\n    :::\n",
                new Options(idPrefix: 'p-'),
            ],
            'line blocks' => [
                "::: |\nline one\n  indented  twice\n\n\tstanza two\\\nafter a break `code`\n:::\n\n"
                . "{.v}\n::: |\n   lead ![i](i.png)\n:::\n",
                null,
            ],
            'mentions, tags and symbols' => ["Hi @alice and #news{.n}, :smile: and :x:{.s}, [@in](http://e.com).\n", null],
            'linked mentions and tags' => [
                "Hi @alice and #news{rel=me}.\n",
                new Options(social: new Social(mentionUrl: 'https://m.example/{name}', tagUrl: 'https://t.example/{name}')),
            ],
            'attributes without sections' => ["# A {#own}\n\n## B {.b}\n\n{.p}\ntext\n", new Options(sections: false)],
            'task lists' => [
                "- [ ] open *one*\n- [x] done\n- [ ]\n\n1. [-] ordered\n\n- [ ] ::: note \"Titled\"\n      body\n      :::\n",
                null,
            ],
            'captions and figures' => [
                "![a](i.png){.c}\n^ A *caption*[^n]\n\n{#code .wide .line-numbers data-line-start=4 data-x=y}\n```php \"src/a.php\"\n"
                . "a = 1;\n```\n^ The code.\n\n> quoted\n^ Said.\n\n| a | b |\n|---|---|\n| 1 | 2 |\n^ Table: numbers\n\n[^n]: Note.\n",
                null,
            ],
            'table spans and block cells' => [
                "| a | b | c |\n|---|---|---|\n| {colspan=2} 1 | 3 |\n| {rowspan=2} x | y | z |\n| q | r |\n",
                null,
            ],
            'abbreviations' => ["*[HTML]: Hyper Text Markup Language\n\nThe HTML spec and [HTML]{abbr=\"x\"} here.\n", null],
            'block images' => ["{.p}\n![alt](i.png){.i}\n\n- ![x](a.png)\n\n  ![y](b.png)\n", null],
            'unexpanded includes' => [
                "{{ a.md }}\n\n> {{ \"b c.md\"#part @lines:1-3 @code }}\n\n- {{ d.md @cols:\"x,y\" }}\n- e\n\n"
                . "{{ f.md }}\n^ A *caption*^[n]\n",
                null,
            ],
            'heading shift' => ["# One\n\n## Two\n\n### Three\n\n#### Four {#four}\n", new Options(headingShift: 3)],
            'heading shift without sections' => ["# One\n\n#### Four {.f}\n", new Options(headingShift: 4, sections: false)],
            'static mode' => ["# A\n\ntext\n", new Options(mode: RenderMode::Static)],
            'denied destinations' => [
                "[x](javascript:alert(1)) ![i](http://e.com/i.png) <http://e.com> and </#t>\n\n{#t}\n| a |\n^ Table #: t\n",
                new Options(urlPolicy: new UrlPolicy(allow: ['https'])),
            ],
            'roundtrip carriers' => [
                $prose . "\n* star\n* list\n\n::: {}\nplain div\n:::\n\n::: |\nverse\n:::\n\n```js\nx\n```\n\n"
                . "See <http://e.com>, [r][] and ![i][r] with `<b>`{=html} and a note[^n].\n\n"
                . "![p](p.png)\n^ Figure #: cap\n\n[^n]: Note.\n",
                new Options(roundtrip: true),
            ],
            'roundtrip with a heading shift' => [
                "# A {#a}\n\n## B\n\n### C\n",
                new Options(roundtrip: true, headingShift: 4, sections: false),
            ],
            'verse lines with inline elements' => [
                "::: |\n  *lead  em*  tail\n   [link  text](http://e.com)  x\n_a_ `c`  [s  p]{.x} ^[n  1]\n\n  *  *\n:::\n",
                null,
            ],
            'placed notes' => [
                "# A\n\nx[^a] y^[inline]\n\n::: footnotes\nBefore the notes.\n:::\n\n## B\n\nz[^b]\n\n> ::: footnotes\n> :::\n\n"
                . "[^a]: Note a.\n\n[^b]: Note b[^a].\n",
                null,
            ],
            'a footnotes directive with no notes' => ["::: footnotes\nonly\n:::\n", null],
            'source lines' => [
                $prose . "\n- [ ] task\n\n:: t\n: d\n\n::: note\nn\n:::\n\n![a](i.png)\n^ Cap\n\n{{ inc.md }}\n\nx[^f]\n\n[^f]: Note.\n",
                new Options(sourceLines: true),
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testReadonlyRenderMatchesTheEnginePath(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        $html = (new TypedHtmlRenderer(self::engineOptions($options)))->render($doc);

        self::assertNotNull($html);
        self::assertSame(EngineOracleFixture::load('TypedHtmlRendererTest/engine')['readonly ' . $this->dataName()], $html);
        self::assertSame($html, Carve::render($doc, $options));
    }

    public function testNodesItDoesNotCoverTakeTheEnginePath(): void
    {
        $source = '{$v}: X' . "\n\n| a |\n" . '^ A {{ $v }}' . "\n";
        $doc = Carve::parse($source);

        self::assertNull((new TypedHtmlRenderer(self::engineOptions(null)))->render($doc));
        self::assertSame(Carve::render($source), Carve::render($doc));
    }

    /**
     * C2-H-080: only a paragraph among blocks writes the long descriptions of its images after itself; a source never
     * spells one, so the tree is decoded.
     */
    public function testLongDescriptionsFollowAParagraphAmongBlocks(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("a [![x](i.png)](http://e.com) b\n\n- ![y](j.png) c\n\n![z](k.png)\n")), true);
        self::assertIsArray($tree);
        $long = static fn (string $text): array => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => $text]]]];
        $tree['children'][0]['children'][1]['children'][0]['longDescription'] = $long('Long x.');
        $tree['children'][1]['children'][0]['children'][0]['children'][0]['longDescription'] = $long('Not written.');
        $tree['children'][2]['children'][0]['longDescription'] = $long('Long z.');
        $doc = Carve::decodeTree((string)json_encode($tree));

        $html = (new TypedHtmlRenderer(self::engineOptions(null)))->render($doc);

        self::assertNotNull($html);
        self::assertStringContainsString('<p>Long x.</p>', $html);
        self::assertStringNotContainsString('Not written.', $html);
        self::assertSame(EngineOracleFixture::load('TypedHtmlRendererTest/engine')['snippet in a caption'], $html);
    }

    /**
     * An expanded include writes its blocks in its place, as if they stood there (HtmlRenderer::documentBlocks()).
     */
    public function testExpandedIncludesWriteTheirBlocks(): void
    {
        $files = ['p.crv' => "# Included\n\nOne paragraph.\n", 'q.crv' => "only\n"];
        $options = new Options(includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        ));
        $source = "Before.\n\n{{ p.crv }}\n\n> {{ q.crv }}\n\n- {{ q.crv }}\n";
        $doc = Carve::parse($source, $options);
        $include = $doc->children[1];

        $html = (new TypedHtmlRenderer(self::engineOptions($options)))->render($doc);

        self::assertInstanceOf(IncludeNode::class, $include);
        self::assertNotNull($include->children);
        self::assertNotNull($html);
        self::assertStringContainsString('<p>One paragraph.</p>', $html);
        self::assertSame(EngineOracleFixture::load('TypedHtmlRendererTest/engine')['expanded includes'], $html);
        self::assertSame($html, Carve::render($doc, $options));
        self::assertTrue(TypedSources::origin($doc)?->includes);
    }

    /**
     * C2-H-206, C2-H-207: a renderer that takes the readonly node is called from the readonly path; a captioned block
     * reaches it as the figure holds it, with only its line options.
     */
    public function testACodeBlockRendererOfReadonlyNodesIsCalledDirectly(): void
    {
        $seen = [];
        $options = new Options(codeBlockRenderer: static function (CodeBlock $node, string $html) use (&$seen): ?string {
            $seen[] = $node->attrs?->keyValues;

            return $node->syntax === 'php' ? '<div class="hl">' . $html . '</div>' : null;
        });
        $source = "```php\na\n```\n\n{.wide data-line-start=3}\n```js\nb\n```\n^ Caption\n\n> ```php\n> c\n> ```\n";
        $doc = Carve::parse($source);

        $html = (new TypedHtmlRenderer(self::engineOptions($options)))->render($doc);

        self::assertNotNull($html);
        self::assertSame([null, [['data-line-start', '3']], null], $seen);
        self::assertSame(EngineOracleFixture::load('TypedHtmlRendererTest/engine')['code block renderer'], $html);
        self::assertSame($html, Carve::render($doc, $options));
    }

    /**
     * A document the readonly path gives up on midway asks the code block renderer once, on the engine path.
     */
    public function testACodeBlockRendererIsAskedOnceWhenTheRenderFallsBack(): void
    {
        $calls = 0;
        $options = new Options(codeBlockRenderer: static function (CodeBlock $node, string $html) use (&$calls): ?string {
            $calls++;

            return null;
        });
        $doc = Carve::parse("```php\na\n```\n\n" . '{$v}: X' . "\n\n| a |\n" . '^ A {{ $v }}' . "\n");

        self::assertNull((new TypedHtmlRenderer(self::engineOptions($options)))->render($doc));
        self::assertSame(0, $calls);
        Carve::render($doc, $options);
        self::assertSame(1, $calls);
    }

    /**
     * C2-H-096, C2-H-097: cross-references take the text of their target, by heading or by numbered caption, with
     * the caption title under `xrefDisplay`.
     */
    public function testCrossReferencesTakeTheTextOfTheirTarget(): void
    {
        $source = "# Intro\n\n{#t}\n| a |\n|---|\n| 1 |\n^ Table #: Numbers -- all of them\n\n"
            . "See </#Intro>, </#t>, </#t>{display=full} and </#missing>; [in a link </#t>](http://e.com).\n";
        foreach ([null, new Options(xrefDisplay: true)] as $options) {
            $doc = Carve::parse($source);

            $html = (new TypedHtmlRenderer(self::engineOptions($options)))->render($doc);

            self::assertNotNull($html);
            $key = 'xref display ' . ($options === null ? 'off' : 'on');
            self::assertSame(EngineOracleFixture::load('TypedHtmlRendererTest/engine')[$key], $html);
        }
    }

    /**
     * A figure group or a note meets an expanded include as one block, which writes the included blocks.
     */
    public function testAnExpandedIncludeMetAsOneBlockWritesItsBlocks(): void
    {
        $files = ['a.md' => "Included *para*.\n"];
        $options = new Options(includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        ));
        $source = "::: figure\n{{ a.md }}\n\n![i](i.png)\n^ cap\n:::\n\nx[^n]\n\n[^n]: {{ a.md }}\n";
        $doc = Carve::parse($source, $options);

        $html = (new TypedHtmlRenderer(self::engineOptions($options)))->render($doc);

        self::assertNotNull($html);
        self::assertStringNotContainsString('{{', $html);
        self::assertSame(EngineOracleFixture::load('TypedHtmlRendererTest/engine')['include in a group ' . $this->dataName()], $html);
    }

    /**
     * A PHP render host sets `xhtml` and `stripAuthoredStyle`, which the readonly writers read like any option.
     */
    public function testARenderHostIsReadFromTheReadonlyPath(): void
    {
        $doc = Carve::parse(
            "# T\n\n{style=\"color: red\" .c}\ntext  \nbreak\n\n***\n\n- [x] done\n\n![i](i.png)\n\n| a |\n| 1 |\n^ Table #: x\n",
        );
        $host = new PhpRender(xhtml: true, stripAuthoredStyle: true);
        $options = self::engineOptions(new Options(roundtrip: true));
        $host->apply($options);

        $html = (new TypedHtmlRenderer($options))->render($doc);

        self::assertNotNull($html);
        self::assertStringNotContainsString('color: red', $html);
        self::assertStringContainsString('<hr />', $html);
        self::assertSame(EngineOracleFixture::load('TypedHtmlRendererTest/engine')['render host'], $html);
        self::assertSame($html, Carve::render($doc, new Options(roundtrip: true), $host));
        self::assertSame($html, Carve::renderWithDiagnostics($doc, new Options(roundtrip: true), $host)->html);
    }

    public function testOneRendererServesDocumentsInTurn(): void
    {
        $renderer = new TypedHtmlRenderer(self::engineOptions(new Options(strictLosses: true)));
        $lossy = Carve::parse("{data-marker=x}\ntext\n");
        $clean = Carve::parse("[b][r]\n");

        self::assertNull($renderer->render($lossy));
        self::assertSame('<p>[b][r]</p>', $renderer->render($clean));
        $this->expectException(CarveRenderError::class);
        Carve::render($lossy, new Options(strictLosses: true));
    }

    public function testACommentAfterAMovedMarkTakesTheEnginePath(): void
    {
        $source = "[x^[n] {% c %}\nmore](http://e.com)\n";

        self::assertSame(Carve::render($source), Carve::render(Carve::parse($source)));
    }

    public function testAnotherHeadingIdModeResolvesAgain(): void
    {
        $source = "# Héllo World\n\ntext\n";
        $options = new Options(headingIds: HeadingIds::Ascii);

        self::assertSame(Carve::render($source, $options), Carve::render(Carve::parse($source), $options));
    }

    public function testADecodedTreeIsResolvedAgain(): void
    {
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse("# A\n\n[x](http://e.com)\n")));

        self::assertSame(Carve::render("# A\n\n[x](http://e.com)\n"), Carve::render($doc));
    }

    private static function engineOptions(?Options $options): EngineOptions
    {
        return $options === null
            ? EngineOptions::from([], ['parse', 'resolve', 'render'])
            : (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);
    }
}
