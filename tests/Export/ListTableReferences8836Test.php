<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The references in the cells and the caption of a list table export alike with and without its extension
 * (markup-carve/carve#8836).
 */
final class ListTableReferences8836Test extends TestCase
{
    /**
     * @var string
     */
    private const TAIL = "\n[ref]: https://example.com\n\n= H\n";

    /**
     * @var string
     */
    private const HEAD = "|  |  |\n| --- | --- |\n";

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function documents(): array
    {
        return [
            'a link and a cross-reference' => [
                "::: list-table\n- - p [site][ref]\n  - </#H>\n:::\n",
                self::HEAD . "| p [site](https://example.com) | [H](#h) |\n\n# H\n",
                "- - p site\n  - H\n\nH\n",
            ],
            'a caption with references and a label' => [
                "::: list-table \"C [k][ref] </#H>\" [Set]\n- - ![i][ref]\n  - x\n:::\n",
                "**Set**\n\n" . self::HEAD . "| ![i](https://example.com) | x |\n\nC [k](https://example.com) [H](#h)\n\n# H\n",
                "C k H\n\nSet\n\n- - i\n  - x\n\nH\n",
            ],
            'a heading in a note that only the caption refers to' => [
                "::: list-table \"C[^n]\"\n- - </#X>\n  - </#c>\n:::\n\n[^n]: = X\n\n  {#c}\n  = Y\n",
                self::HEAD . "| [X](#x) | [Y](#y) |\n\nC[^n]\n\n[ref]: https://example.com\n\n# H\n\n[^n]: # X\n\n    # Y\n",
                "C[n]\n\n- - X\n  - Y\n\n[ref]: https://example.com\n\nH\n\n[^n]: X\n\nY\n",
            ],
            'references without a target' => [
                "::: list-table\n- - [no][gone]\n  - </#gone>\n:::\n",
                self::HEAD . "| [no\\][gone\\] | </#gone> |\n\n[ref]: https://example.com\n\n# H\n",
                "- - [no][gone]\n  - </#gone>\n\n[ref]: https://example.com\n\nH\n",
            ],
            'a heading in a cell' => [
                "::: list-table\n- - == H\n  - </#H>\n:::\n",
                self::HEAD . "| H | H |\n\n[ref]: https://example.com\n\n# H\n",
                "- - H\n  - H\n\n[ref]: https://example.com\n\nH\n",
            ],
            'a reference beside an include with its own definition' => [
                "::: list-table\n- - [site][ref]\n  - {{ b }}\n:::\n",
                self::HEAD . "| [site](https://example.com) | [x](/in) |\n\n# H\n",
                "- - site\n  - x\n\nH\n",
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testTheReferencesResolve(string $table, string $markdown, string $plain): void
    {
        foreach ([[], [ListTable::bundle()]] as $extensions) {
            $tree = self::parse($table . self::TAIL, $extensions);
            foreach ([$tree, Carve::decodeTree(Carve::encodeTree($tree))] as $input) {
                self::assertSame($markdown, Carve::writeTo('markdown', $input));
                self::assertSame($plain, Carve::writeTo('plain', $input));
            }
            self::assertSame(
                Carve::writeTo('ansi', self::parse($table . self::TAIL, [])),
                Carve::writeTo('ansi', $tree),
            );
        }
    }

    public function testAHeadingInANoteOfTheCaptionTakesTheIdOfTheParse(): void
    {
        $table = "::: list-table \"C[^a]\"\n- - </#X>\n:::\n\n[^a]: = X\n";
        foreach ([[], [ListTable::bundle()]] as $extensions) {
            foreach ([$table . "\n{#z}\n= Z\n", "{{ f }}\n"] as $source) {
                $tree = self::parse($source, $extensions, $table);
                foreach ([$tree, Carve::decodeTree(Carve::encodeTree($tree))] as $input) {
                    self::assertStringContainsString('| [X](#x) |', Carve::writeTo('markdown', $input));
                }
            }
            $source = "::: list-table \"C[^a]\"\n- - </#x-y> </#X-Y>\n:::\n\n[^a]: = X Y\n";
            foreach (['[X Y](#x-y) </#X-Y>' => HeadingIds::Lower, '</#x-y> </#X-Y>' => HeadingIds::Off] as $cell => $ids) {
                $tree = Carve::parse($source, new Options(headingIds: $ids, extensions: $extensions));
                self::assertStringContainsString('| ' . $cell . ' |', Carve::writeTo('markdown', $tree));
            }
        }
    }

    public function testASnippetOfAnIncludeInACellIsFound(): void
    {
        $included = "in {{ \$v }}\n\n{\$v}: inner\n";
        foreach ([[], [ListTable::bundle()]] as $extensions) {
            $tree = self::parse("::: list-table\n- - {{ a }}\n:::\n\n{\$v}: outer\n", $extensions, $included);
            self::assertSame("|  |\n| --- |\n| in inner |\n", Carve::writeTo('markdown', $tree));
            self::assertSame("- - in inner\n", Carve::writeTo('plain', $tree));
        }
    }

    public function testASnippetOfAnIncludeResolvesInItsFileBesideAnUnresolvedView(): void
    {
        $source = "{{ f }}\n\n{{ \$v }}\n\n::: details\n= Z\n:::\n\n= K\n\n[r]: /out\n";
        $included = "{\$v}: </#K> [q][r]\n\n[r]: /in\n";
        foreach ([[], [Details::bundle()]] as $extensions) {
            $output = Carve::writeTo('markdown', self::parse($source, $extensions, $included));
            self::assertStringContainsString('[K](#k) [q](/in)', $output);
        }
    }

    public function testAnExporterReadsResolvedSlots(): void
    {
        $exporter = static function (Node $node): string {
            $numbers = [];
            foreach ((new NodeWalker($node))->filter(FootnoteRef::class) as $mark) {
                $numbers[] = $mark->number;
            }

            return json_encode($numbers) . "\n\n";
        };
        $table = array_values(ListTable::bundle()->definitions())[0];
        $source = "::: list-table\n- - a[^n]\n:::\n\n[^n]: note\n";
        $json = Carve::encodeTree(self::parse($source, [new Bundle([$table])]));
        $unresolved = (string)preg_replace(['/,"number":\d+/', '/,"stages":\[[^]]*\]/', '/"stages":\[[^]]*\],/'], '', $json);
        self::assertStringNotContainsString('"number"', $unresolved);
        $options = new Options(extensions: [new Bundle([$table->withExporter(ExportTarget::Markdown, $exporter)])]);
        $output = (new MarkdownExporter())->export(Carve::decodeTree($unresolved), $options)->output;

        self::assertStringStartsWith("[1,null]\n", $output);
    }

    public function testALintDoesNotWalkTheCaptionThatTheHtmlLeavesOut(): void
    {
        $source = "::: list-table \"c[^n]\"\n- - a\n:::\n\n{\$v}: go </#In>\n\nx {{ \$v }}\n\n[^n]: n\n\n  == In\n";
        $findings = Carve::lint($source, new Options(extensions: [ListTable::bundle()->withoutRenderers()]));

        self::assertContains('broken-crossref', array_map(static fn (Diagnostic $one): string => $one->code->value, $findings));
    }

    public function testAnEditedTreeKeepsItsHeadingIds(): void
    {
        $source = "= Alpha\n\n</#Alpha> </#X>\n\n::: list-table \"C[^n]\"\n- - = In\n:::\n\n[^n]: = X\n";
        $json = Carve::encodeTree(self::parse($source, [ListTable::bundle()]));
        $edited = str_replace('"value":"Alpha"', '"value":"Beta"', $json);
        self::assertNotSame($json, $edited);

        self::assertStringContainsString("Beta\n\nBeta X\n", Carve::writeTo('plain', Carve::decodeTree($edited)));
    }

    /**
     * @param string $source
     * @param list<\MarkupCarve\Carve\Extension\Bundle> $extensions
     * @param string $included
     */
    private static function parse(string $source, array $extensions, string $included = "[x][ref]\n\n[ref]: /in\n"): Document
    {
        $resolver = static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            text: $included,
            id: $request->path,
        );

        return Carve::parse($source, new Options(includes: new Includes($resolver), extensions: $extensions));
    }

    public function testNotesOfACaptionCountBehindThoseOfTheRows(): void
    {
        $source = "::: list-table \"C[^a]\"\n- - D[^b]\n:::\n\nx[^c]\n\n</#a> </#b> </#c>\n\n"
            . "[^b]: {#b}\n  = H\n\n[^a]: {#a}\n  = H\n\n[^c]: {#c}\n  = H\n";
        foreach ([[ListTable::bundle()], []] as $extensions) {
            foreach (['', "{{ q }}\n\n"] as $include) {
                $markdown = Carve::writeTo('markdown', self::parse($include . $source, $extensions, "q\n"));
                self::assertStringContainsString("\n[H](#h-1) [H](#h) [H](#h-2)\n", $markdown);
            }
        }
    }

    public function testNotesOfALongDescriptionDoNotCount(): void
    {
        foreach (["y[^a]\n", "::: list-table \"C[^a]\"\n- - D\n:::\n"] as $first) {
            $source = "![i](a.png)\n\n{$first}\nx[^b]\n\n</#a> </#b>\n\n[^a]: {#a}\n  = H\n\n[^b]: {#b}\n  = H\n";
            $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
            $tree['children'][0]['children'][0]['longDescription'] = [
                ['type' => 'paragraph', 'children' => [['type' => 'footnote_ref', 'key' => 'b', 'namespace' => 'footnote']]],
            ];
            $markdown = Carve::writeTo('markdown', Carve::decodeTree((string)json_encode($tree)));
            self::assertStringContainsString("\n[H](#h) [H](#h-1)\n", $markdown);
        }
    }

    public function testAHeadingInANoteOfALongDescriptionKeepsItsId(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("![i](a.png)\n\n</#a>\n\n[^b]: {#a}\n  = Alpha\n\n{#a}\n= B\n")), true);
        $tree['children'][0]['children'][0]['longDescription'] = [
            ['type' => 'paragraph', 'children' => [['type' => 'footnote_ref', 'key' => 'b', 'namespace' => 'footnote']]],
        ];
        $markdown = Carve::writeTo('markdown', Carve::decodeTree((string)json_encode($tree)));
        self::assertStringContainsString("\nAlpha\n", $markdown);
    }

    public function testNotesInAnExtensionWithAnExporterDoNotCount(): void
    {
        $paragraph = static fn (array ...$inline): array => ['type' => 'paragraph', 'children' => $inline];
        $tree = json_decode(Carve::encodeTree(Carve::parse("x[^a]\n\n</#a>\n\n[^a]: {#a}\n  = H\n\n[^b]: {#b}\n  = H\n")), true);
        $tree['extensions'] = [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => []]];
        array_unshift($tree['children'], [
            'type' => 'block_extension',
            'name' => 'x.y',
            'version' => '1',
            'children' => [],
            'fallback' => [$paragraph(['type' => 'footnote_ref', 'key' => 'b', 'namespace' => 'footnote'])],
        ]);
        $extension = (new ExtensionDefinition('x.y', '1'))->withExporter(ExportTarget::Markdown, static fn (): string => 'custom');
        $options = new Options(extensions: [$extension]);
        $markdown = Carve::writeTo('markdown', Carve::decodeTree((string)json_encode($tree)), $options);
        self::assertStringContainsString("\n[H](#h)\n", $markdown);
    }

    public function testASectionBesideAHeadingInANoteIsExported(): void
    {
        foreach (['' => "s\n\nx[^a]\n\n[^a]: # H\n", "{{ q }}\n\n" => "s\n\nq\n\nx[^a]\n\n[^a]: # H\n"] as $include => $markdown) {
            $tree = json_decode(Carve::encodeTree(self::parse($include . "x[^a]\n\n[^a]: {#a}\n  = H\n", [], "q\n")), true);
            $text = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 's']]];
            array_unshift($tree['children'], ['type' => 'section', 'children' => [$text]]);
            self::assertSame($markdown, Carve::writeTo('markdown', Carve::decodeTree((string)json_encode($tree))));
        }
    }

    /**
     * @return array<string, array{\Closure}>
     */
    public static function exporters(): array
    {
        return [
            'fallback' => [static fn (Node $node, ExportHost $host): string => $host->fallback()],
            'wrapped' => [static fn (Node $node, ExportHost $host): string => '<i>' . $host->fallback() . '</i>'],
            'replaced' => [static fn (): string => 'custom'],
        ];
    }

    /**
     * What an exporter writes is unknown before it runs, and it runs once.
     */
    #[DataProvider('exporters')]
    public function testNotesThatAnExporterMayWriteKeepTheSourceOrder(Closure $exporter): void
    {
        $runs = 0;
        $counted = static function (Node $node, ExportHost $host) use ($exporter, &$runs): string {
            $runs++;

            return $exporter($node, $host);
        };
        $options = new Options(extensions: [(new ExtensionDefinition('x.y', '1'))->withExporter(ExportTarget::Markdown, $counted)]);
        $sources = [
            "x[^a]\n\n</#a> </#b>\n\n[^a]: {#a}\n  = H\n\n[^b]: {#b}\n  = H\n" => '[H](#h) [H](#h-1)',
            "x[^a]\n\n</#a> </#b>\n\n[^b]: {#b}\n  = H\n\n[^a]: {#a}\n  = H\n" => '[H](#h-1) [H](#h)',
            "x\n\n</#b>\n\n[^b]: {#b}\n  = Beta\n" => '[Beta](#beta)',
        ];
        $reference = ['type' => 'footnote_ref', 'key' => 'b', 'namespace' => 'footnote'];
        $paragraph = static fn (array $inline): array => ['type' => 'paragraph', 'children' => [$inline]];
        $extended = static fn (string $type, array $fallback): array => [
            'type' => $type,
            'name' => 'x.y',
            'version' => '1',
            'children' => [],
            'fallback' => $fallback,
        ];
        $blocks = [
            $extended('block_extension', [$paragraph($reference)]),
            $paragraph($extended('inline_extension', [$reference])),
        ];
        foreach ($sources as $source => $links) {
            foreach ($blocks as $block) {
                $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
                $tree['extensions'] = [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => []]];
                array_unshift($tree['children'], $block);
                $runs = 0;
                $markdown = Carve::writeTo('markdown', Carve::decodeTree((string)json_encode($tree)), $options);
                self::assertStringContainsString("\n\n$links\n\n", $markdown, $block['type'] . ': ' . $source);
                self::assertSame(1, $runs);
            }
        }
    }

    public function testExportersThatDecideDifferentlyKeepTheSourceOrder(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("[^a] [^b]\n\n</#a> </#b>\n\n[^b]: {#b}\n  = H\n\n[^a]: {#a}\n  = H\n")), true);
        foreach (['x.keep' => 'b', 'x.drop' => 'a'] as $name => $key) {
            $reference = ['type' => 'footnote_ref', 'key' => $key, 'namespace' => 'footnote'];
            $tree['extensions'][] = ['name' => $name, 'version' => '1', 'required' => false, 'slots' => []];
            array_unshift($tree['children'], [
                'type' => 'block_extension',
                'name' => $name,
                'version' => '1',
                'children' => [],
                'fallback' => [['type' => 'paragraph', 'children' => [$reference]]],
            ]);
        }
        $keep = static fn (Node $node, ExportHost $host): string => $host->fallback();
        $drop = static fn (): string => 'custom';
        $options = new Options(extensions: [
            (new ExtensionDefinition('x.keep', '1'))->withExporter(ExportTarget::Markdown, $keep),
            (new ExtensionDefinition('x.drop', '1'))->withExporter(ExportTarget::Markdown, $drop),
        ]);
        $markdown = Carve::writeTo('markdown', Carve::decodeTree((string)json_encode($tree)), $options);
        self::assertStringContainsString("\n[H](#h-1) [H](#h)\n", $markdown);
    }

    public function testABareUrlInTheLabelOfAContainerInACellIsEscaped(): void
    {
        $source = ":::: list-table\n- - ::: box [https://example.com]\n    x\n    :::\n::::\n";
        foreach ([[], [ListTable::bundle()]] as $extensions) {
            $markdown = Carve::writeTo('markdown', Carve::parse($source, new Options(extensions: $extensions)));
            self::assertStringContainsString('| **https\\://example.com** x |', $markdown);
        }
    }

    public function testAReferenceInASlotThatNoExportWritesUsesNoDefinition(): void
    {
        $tree = json_decode(Carve::encodeTree(self::parse("[r]: /outer\n\n{{ q }}\n", [], "q\n")), true);
        $paragraph = static fn (array $inline): array => ['type' => 'paragraph', 'children' => [$inline]];
        $text = ['type' => 'text', 'value' => 'x'];
        $link = ['type' => 'link', 'href' => '/outer', 'key' => 'r', 'namespace' => 'link', 'refForm' => 'full', 'children' => [$text]];
        $tree['extensions'] = [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => ['extra']]];
        $tree['children'][] = [
            'type' => 'block_extension',
            'name' => 'x.y',
            'version' => '1',
            'children' => [],
            'slots' => ['extra' => [$paragraph($link)]],
            'fallback' => [$paragraph($text)],
        ];
        $document = Carve::decodeTree((string)json_encode($tree));
        self::assertSame("[r]: /outer\n\nq\n\nx\n", Carve::writeTo('markdown', $document));
        self::assertSame("[r]: /outer\n\nq\n\nx\n", Carve::writeTo('plain', $document));
    }

    public function testADefinitionWhoseKeyAnIncludedFileDefinesAgainKeepsItsLine(): void
    {
        $files = [
            'one' => "[x][r]\n\n[r]: /one\n",
            'two' => "[y][s]\n",
            'def' => "{\$s}: [c][k]\n\n[k]: /def\n",
            'use' => "[k]: /child\n\n{{ \$s }}\n",
        ];
        $expected = [
            "[r]: /top\n\n{{ one }}\n" => ["[r]: /top\n\n[x](/one)\n", "[r]: /top\n\nx\n"],
            "[s]: /top\n\n{{ two }}\n" => ["[y](/top)\n", "y\n"],
            "[k]: /top\n\n{{ \$s }}\n\n{{ def }}\n" => ["[k]: /top\n\n[c](/def)\n", "[k]: /top\n\nc\n"],
            "{\$s}: [c][k]\n\n[k]: /top\n\n{{ use }}\n" => ["[k]: /child\n\n[c](/top)\n", "[k]: /child\n\nc\n"],
        ];
        foreach ($expected as $source => $outputs) {
            $resolver = static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
                text: $files[$request->path],
                id: $request->path,
            );
            $tree = Carve::parse($source, new Options(includes: new Includes($resolver)));
            self::assertSame($outputs, [Carve::writeTo('markdown', $tree), Carve::writeTo('plain', $tree)]);
        }
    }
}
