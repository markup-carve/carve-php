<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Details;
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
}
