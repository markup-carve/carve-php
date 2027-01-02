<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use Generator;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    /**
     * C2-H-220: the rows and bodies of a table, on the readonly path and with a registered document transform.
     *
     * @return \Generator<string, array{string, string, string, bool}>
     */
    public static function tables(): Generator
    {
        $body = static fn (string ...$rows): string => "  <tbody>\n"
            . implode('', array_map(static fn (string $row): string => '    <tr>' . $row . "</tr>\n", $rows)) . "  </tbody>\n";
        $del = static fn (string $html): string => '<del class="carve-diff">' . $html . '</del>';
        $ins = static fn (string $html): string => '<ins class="carve-diff">' . $html . '</ins>';
        $bodies = static fn (string ...$rows): string => '{body-rows="' . implode(',', array_fill(0, count($rows), 1)) . "\"}\n"
            . implode('', array_map(static fn (string $row): string => '| ' . $row . " |\n", $rows));
        $cases = [
            'a row under a combined span' => [
                "| North | < |\n| Oslo | Bergen |\n", "| North | < |\n| ^ | < |\n",
                $body(
                    '<td colspan="2">' . $del('North') . '</td><td rowspan="2" colspan="2">' . $ins('North') . '</td>',
                    '<td>' . $del('Oslo') . '</td><td>' . $del('Bergen') . '</td>',
                ),
            ],
            'a row of one column under a span' => [
                "| North |\n| Oslo |\n", "| North |\n| ^ |\n",
                $body('<td>' . $del('North') . '</td><td rowspan="2">' . $ins('North') . '</td>', '<td>' . $del('Oslo') . '</td>'),
            ],
            'a cell in the second body' => [
                $bodies('a', 'b'), $bodies('a', 'c'), $body('<td>a</td>') . $body('<td>' . $del('b') . $ins('c') . '</td>'),
            ],
            'an added body' => [
                $bodies('a', 'c'), $bodies('a', 'b', 'c'),
                $body('<td>a</td>') . $body('<td>' . $ins('b') . '</td>') . $body('<td>c</td>'),
            ],
            'a removed body' => [
                $bodies('a', 'b', 'c'), $bodies('b', 'c'),
                $body('<td>' . $del('a') . '</td>') . $body('<td>b</td>') . $body('<td>c</td>'),
            ],
            'a moved body' => [
                $bodies('a', 'b'), $bodies('b', 'a'),
                $body('<td>' . $ins('b') . '</td>') . $body('<td>a</td>') . $body('<td>' . $del('b') . '</td>'),
            ],
            'head, body and foot' => [
                "{header-rows=1 body-rows=\"1,1\"}\n| h |\n| a |\n| b |\n", "{body-rows=\"1,1\" footer-rows=1}\n| a |\n| c |\n| f |\n",
                "  <thead>\n    <tr><td>" . $del('h') . "</td></tr>\n  </thead>\n" . $body('<td>a</td>')
                    . $body('<td>' . $del('b') . $ins('c') . '</td>')
                    . "  <tfoot>\n    <tr><td>" . $ins('f') . "</td></tr>\n  </tfoot>\n",
            ],
            'an empty row' => ["| a |\n", "| a |\n| |\n", $body('<td>a</td>', '<td>' . $ins('') . '</td>')],
            'a cell beside raw table tags' => [
                "| a `</td><td>`{=html} | b |\n", "| a `</td><td>`{=html} | c |\n",
                $body('<td>a </td><td></td><td>' . $del('b') . $ins('c') . '</td>'),
            ],
            'a caption with raw table tags' => [
                "| a |\n^ x `</caption>`{=html} b\n", "| a |\n^ x `</caption>`{=html} c\n",
                '  <caption>x </caption> ' . $del('b') . $ins('c') . "</caption>\n" . $body('<td>a</td>'),
            ],
        ];
        foreach ($cases as $name => [$before, $after, $html]) {
            yield $name . ', readonly path' => [$before, $after, "<table>\n" . $html . '</table>', false];
            yield $name . ', document transform' => [$before, $after, "<table>\n" . $html . '</table>', true];
        }
    }

    #[DataProvider('tables')]
    public function testRowsAndBodiesOfATable(string $before, string $after, string $html, bool $transform): void
    {
        self::assertSame($html, Carve::renderDiff(Carve::parse($before), Carve::parse($after), $this->tableOptions($transform)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testACaptionComparesItsWrittenBlocks(bool $transform): void
    {
        $diff = fn (array $old, array $next): string => $this->treeDiff(['a'], $old, ['a'], $next, $transform);
        $hidden = static fn (string $value): array => ['type' => 'comment', 'form' => 'line', 'value' => $value];
        [$one, $two, $three] = [$this->paragraph('one'), $this->paragraph('two'), $this->paragraph('three')];

        $html = $diff([$one, $two], [$one, $three]);
        self::assertMatchesRegularExpression('~<caption><del[^>]*>\s*<p>one</p>\s*<p>two</p>\s*</del><ins[^>]*>~', $html);
        self::assertStringContainsString('<p>three</p>', $html);
        self::assertStringContainsString('<caption>one</caption>', $diff([$one, $hidden('x')], [$one, $hidden('y')]));
        self::assertStringContainsString(
            '<caption><del class="carve-diff">two</del><ins class="carve-diff">three</ins></caption>',
            $diff([$two, $hidden('x')], [$three, $hidden('x')]),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCellsOfASuppliedTree(bool $transform): void
    {
        $paragraph = fn (string $text): array => $this->paragraph($text) + ['attrs' => ['id' => 'p']];
        self::assertStringContainsString(
            '<td><p id="p"><del class="carve-diff">b</del><ins class="carve-diff">c</ins></p></td>',
            $this->treeDiff([$paragraph('b')], null, [$paragraph('c')], null, $transform),
        );
        $raw = ['type' => 'raw_block', 'format' => 'html', 'value' => '<span title="</td><td>">a</span>'];
        $text = ['type' => 'text', 'value' => 'b'];
        $hidden = static fn (string $value): array => [

            'type' => 'paragraph',
            'children' => [
                $text,
                ['type' => 'comment', 'form' => 'braced', 'value' => $value],
            ],
        ];
        self::assertStringNotContainsString(
            'carve-diff',
            $this->treeDiff([$raw, 'x'], [$hidden('x')], [$raw, 'x'], [$hidden('y')], $transform),
        );
        $include = ['type' => 'include', 'path' => 'f', 'file' => 'f', 'children' => [$paragraph('in')]];
        self::assertStringContainsString('<p id="p">in</p>', $this->treeDiff(['a'], [$include], ['b'], [$include], $transform));
        $html = $this->treeDiff([$raw, 'x'], null, [$raw, 'y'], null, $transform);
        self::assertStringContainsString($raw['value'], $html);
        self::assertSame(2, substr_count($html, '<table>'));
        self::assertSame(1, substr_count($html, '<ins'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testATableRendersAFixedNumberOfTimes(bool $transform): void
    {
        $count = function (int $rows) use ($transform): int {
            $calls = 0;
            $resolve = static function () use (&$calls): ?string {
                $calls++;

                return null;
            };
            $source = '{body-rows="1,' . ($rows + 1) . "\"}\n| @bob |\n" . str_repeat("| a |\n", $rows) . "| b |\n";
            $options = new Options(
                rawHtml: true,
                extensions: $this->tableOptions($transform)->extensions,
                social: new Social(resolveMention: $resolve),
            );
            Carve::renderDiff(Carve::parse($source), Carve::parse(str_replace('| b |', '| c |', $source)), $options);

            return $calls;
        };
        self::assertGreaterThan(0, $count(2));
        self::assertSame($count(2), $count(40));
    }

    /**
     * @return array<string, mixed>
     */
    private function paragraph(string $text): array
    {
        return ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => $text]]];
    }

    /**
     * The diff of two tables of one row, whose cells are texts or blocks.
     *
     * @param list<string|array<string, mixed>> $old
     * @param list<array<string, mixed>>|null $oldCaption
     * @param list<string|array<string, mixed>> $next
     * @param list<array<string, mixed>>|null $nextCaption
     * @param bool $transform
     */
    private function treeDiff(array $old, ?array $oldCaption, array $next, ?array $nextCaption, bool $transform): string
    {
        $tree = static function (array $cells, ?array $caption): Document {
            $row = array_map(static fn (string|array $cell): array => [

                'type' => 'table_cell',
                'header' => false,
                'children' => [
                    is_array($cell) ? $cell : ['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $cell]]],
                ],
            ], $cells);
            $table = [
                'type' => 'table',
                'columns' => array_fill(0, count($cells), ['type' => 'table_column']),
                'children' => [['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => $row]]]],
            ];
            if ($caption !== null) {
                $table['caption'] = ['type' => 'caption', 'children' => $caption];
            }

            return Carve::decodeTree(json_encode(
                ['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]],
                JSON_THROW_ON_ERROR,
            ));
        };

        return Carve::renderDiff($tree($old, $oldCaption), $tree($next, $nextCaption), $this->tableOptions($transform));
    }

    private function tableOptions(bool $transform): Options
    {
        $same = new ExtensionDefinition('org.example.same', '1.0', documentTransform: static fn (Document $doc): Document => $doc);

        return new Options(rawHtml: true, extensions: $transform ? [$same] : []);
    }
}
