<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\Exports;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownExport;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\NodeExporter;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\Social;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options as EngineOptions;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TypedMarkdownExportTest extends TestCase
{
    /**
     * Every clause case and example the readonly export takes writes the bytes and the losses of the engine export.
     */
    public function testCorpusInputsMatchTheEngineExport(): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() + Corpus::examples() as $id => $case) {
            if (!is_string($case['input'] ?? null) || ($case['options'] ?? []) !== []) {
                continue;
            }
            try {
                $doc = Carve::parse($case['input']);
            } catch (Throwable) {
                continue;
            }
            $markdown = (new TypedMarkdownExport(EngineOptions::from([])))->export($doc, TypedSources::origin($doc));
            if ($markdown === null) {
                continue;
            }
            $taken++;
            $engine = Exports::run('markdown', TypedSources::internal($doc), []);
            self::assertSame($engine->output, $markdown->output, (string)$id);
            self::assertEquals($engine->diagnostics, $markdown->diagnostics, (string)$id);
            self::assertSame($engine->suppressedDiagnostics, $markdown->suppressedDiagnostics, (string)$id);
        }
        self::assertGreaterThan(1900, $taken);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        $doc = "---\ntitle: x\n---\n# Title\n\nSome *strong* _em_ `code` [link](http://e.com \"t\") and \"quotes\" -- dash, snake_case_name"
            . " and _a_b_ www.example.com a@b.co.\n\n## Next\n\n> quoted\n> more\n\n- a\n- [x] done\n  1. inner\n\n"
            . "```php \"t.php\"\n<?php\n```\n\n***\n\n| a | b |\n| 1 | 2 |\n\n:: term\n: description\n\n::: note \"Heads up\"\n"
            . "body[^n] and ^[inline note] {=mark=} {+ins+} H{~2~}O </#title>\n:::\n\n| line one\n|   two  spaced\n\n"
            . "[ref]: http://r.example \"R\"\n\nSee [r][ref] and ![alt](i.png).\n\n[^n]: The note.\n";

        return [
            'defaults' => [$doc, null],
            'plain typography' => [$doc, new Options(smartTypography: false)],
            'max losses' => [$doc, new Options(maxLosses: 3)],
            'heading shift' => ["# One\n\n##### Five {#five}\n\n> ###### Six\n\nSee [five](#five).\n", new Options(headingShift: 2)],
            'extensions' => ["See :wiki[Main_Page|home] and :x.y[a_b]{.c} here_too.\n\n::a[x *y*]{}\n", null],
            'roundtrip' => [
                "::: warning \"Careful\" {#w}\n| a line\n|   indented\n\n:::: {.box}\ninner\n::::\n:::\n\n::: note\nplain\n:::\n\n"
                    . "| verse\n\n::: {.inline}\ndiv body\n:::\n",
                new Options(roundtrip: true),
            ],
            'comment profile' => [
                "- *a* and @x\n- `b` <https://e.example>\n\n> quoted **b**\n",
                new Options(profile: RenderProfile::Comment, social: new Social(mentionUrl: 'https://m.example/{name}')),
            ],
            'social' => [
                "@alice and #bug, [see @bob](/u) and @carol_x_y_\n",
                new Options(social: new Social(mentionUrl: 'https://m.example/{name}', tagUrl: 'https://t.example/{name}')),
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testThePublicExporterReadsTheReadonlyNodes(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        $selected = (new OptionsConverter($options))->toSelectedArray();

        $markdown = (new TypedExports())->markdown($doc, $options);

        $engine = Exports::run('markdown', TypedSources::internal($doc), $selected);

        self::assertNotNull($markdown);
        self::assertSame($engine->output, $markdown->output);
        self::assertEquals($engine->diagnostics, $markdown->diagnostics);
        self::assertSame($markdown->output, (new MarkdownExporter())->write($doc, $options));
        self::assertSame($markdown->output, Carve::writeTo('markdown', $doc, $options));
    }

    /**
     * A loss the engine export records is recorded by the readonly export too, with its path, range and cap.
     */
    public function testTheReadonlyExportReportsTheLossesOfTheEngineExport(): void
    {
        $source = "::: {.box} \"A **bold** title\"\ninside\n:::\n\n"
            . "{#intro}\nA paragraph.\n\n```=html\n<b>x</b>\n```\n\n{{ missing.crv }}\n\n1. {.x}\n   a\n\n"
            . "| a |\n|= b |\n^ The table.\n";
        $doc = Carve::parse($source);

        foreach ([null, new Options(maxLosses: 2)] as $options) {
            $typed = (new TypedExports())->markdown($doc, $options);
            $engine = Exports::run('markdown', TypedSources::internal($doc), (new OptionsConverter($options))->toSelectedArray());

            self::assertNotNull($typed);
            self::assertSame($engine->output, $typed->output);
            self::assertEquals($engine->diagnostics, $typed->diagnostics);
            self::assertSame($engine->suppressedDiagnostics, $typed->suppressedDiagnostics);
        }
        self::assertSame(
            [
                'markdown-container-flattened', 'markdown-attributes-dropped', 'raw-html-escaped', 'include-unresolved',
                'markdown-attributes-dropped', 'table-header-row-demoted', 'markdown-caption-flattened',
            ],
            (new MarkdownExporter())->export($doc)->codes(),
        );
    }

    public function testStrictLossesThrowsTheEngineError(): void
    {
        $doc = Carve::parse("{#intro}\nA paragraph.\n");

        $this->expectException(CarveExportError::class);

        (new TypedExports())->markdown($doc, new Options(strictLosses: true));
    }

    /**
     * Inputs the readonly export now writes itself (stage A5): snippets, list tables, degrading profiles, every heading
     * id mode, abbreviations past the parse budget, headings in notes and registered exporters that take readonly nodes.
     *
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null, 2: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function formerEngineInputs(): array
    {
        $snippets = "[ref]: http://r.example\n\n{\$v .c}: see [r][ref], *x* and ^[note {{ \$w }}]\n\n{\$w}: W\n\n"
            . "# Head\n\nA {{ \$v }} and {{ \$missing }}.\n\n{{ \$v }}\n\n- {{ \$w }}\n";
        $profiled = "---\nt: 1\n---\n\n# Title\n\n> - a *b* [l](http://e.example)\n>   > deep {% c %}\n\n"
            . "| a | b |\n| 1 | 2 |\n^ Cap\n\n{% only %}\n\n[d]: http://d.example\n\n:: term\n: desc[^n]\n\n[^n]: Note.\n";

        return [
            'snippets' => [$snippets, null, null],
            'snippets under roundtrip' => [$snippets, null, new Options(roundtrip: true, maxLosses: 2)],
            'list table div' => [
                "{header-rows=1 aligns=\"right\"}\n::: list-table \"Cap\" [grp]\n- - a\n  - ^\n- - > q\n  - b\n:::\n",
                null,
                null,
            ],
            'comment profile' => [$profiled, null, new Options(profile: RenderProfile::Comment)],
            'minimal profile' => [$profiled, null, new Options(profile: RenderProfile::Minimal, headingShift: 2)],
            'ascii heading ids' => ["# Héllo\n\nSee </#Hello> and [Héllo][].\n", new Options(headingIds: HeadingIds::Ascii), null],
            'heading in a note' => ["# A\n\nText[^1]\n\n[^1]: = A\n        more\n", null, null],
        ];
    }

    #[DataProvider('formerEngineInputs')]
    public function testFormerEngineInputsTakeTheReadonlyPath(string $source, ?Options $parse, ?Options $options): void
    {
        $doc = Carve::parse($source, $parse);

        $typed = (new TypedExports())->markdown($doc, $options);
        $engine = Exports::run('markdown', TypedSources::internal($doc), (new OptionsConverter($options))->toSelectedArray());

        self::assertNotNull($typed);
        self::assertSame($engine->output, $typed->output);
        self::assertEquals($engine->diagnostics, $typed->diagnostics);
        self::assertSame($engine->suppressedDiagnostics, $typed->suppressedDiagnostics);
    }

    public function testAProfileByteLimitRefusesTheSourceAsTheEnginePathDoes(): void
    {
        $doc = Carve::parse(str_repeat('word ', 2100) . "\n");

        try {
            (new TypedExports())->markdown($doc, new Options(profile: RenderProfile::Minimal));
            $this->fail('a source past the profile limit was exported');
        } catch (CarveInputError $error) {
            $this->assertSame([RenderProfile::Minimal, 10000], [$error->profile, $error->limit]);
            $this->assertSame('the source exceeds the minimal profile limit of 10000 bytes', $error->getMessage());
        }
    }

    public function testAListTableExtensionTakesTheReadonlyPath(): void
    {
        $source = "::: list-table \"T\"\n- - a\n  - <\n- - [x](javascript:y)\n:::\n";
        $doc = Carve::parse($source, new Options(extensions: [ListTable::bundle()]));

        $typed = (new TypedExports())->markdown($doc, null);
        $engine = Exports::run('markdown', TypedSources::internal($doc), []);

        self::assertNotNull($typed);
        self::assertSame($engine->output, $typed->output);
        self::assertEquals($engine->diagnostics, $typed->diagnostics);
    }

    /**
     * A copy resolves its references in the file of its definition (C2-N-092), and a use in a list table's rows takes
     * its copy there.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function scopedSnippets(): array
    {
        $files = ['inc.crv' => "{\$v}: [a][r] and HTML\n\n[r]: /inside\n\n*[HTML]: inner\n"];
        $resolver = static function (array $request) use ($files): array {
            $text = $files[$request['path']] ?? null;

            return $text === null ? ['error' => 'not_found'] : ['text' => $text, 'id' => $request['path']];
        };

        return [
            'definition in an include' => [
                "[r]: /outer\n\n*[HTML]: outer\n\n{{ inc.crv }}\n\nOut {{ \$v }}.\n",
                ['includes' => ['resolver' => $resolver]],
            ],
            'use in list table rows' => [
                "{\$x}: hello\n\n::: list-table \"Cap {{ \$x }}\"\n- - {{ \$x }}\n  - b\n:::\n",
                ['extensions' => [ListTable::bundle()]],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $parse
     */
    #[DataProvider('scopedSnippets')]
    public function testScopedSnippetCopiesMatchTheEngineExport(string $source, array $parse): void
    {
        $doc = Carve::parse($source, Opts::of($parse));

        $typed = (new TypedExports())->markdown($doc, null);
        $engine = Exports::run('markdown', TypedSources::internal($doc), []);

        self::assertNotNull($typed);
        self::assertSame($engine->output, $typed->output);
        self::assertEquals($engine->diagnostics, $typed->diagnostics);
    }

    /**
     * A registered exporter gets the readonly node, as a closure or a `NodeExporter`, on the readonly and the engine
     * path alike (D3).
     */
    public function testRegisteredExportersTakeTheReadonlyNode(): void
    {
        $transform = static function (Claim $claim): ?InlineExtension {
            $core = $claim->typedNode();

            return $core instanceof InlineExtension
                ? new InlineExtension([], 'x.wiki', '1', fallback: $core->children)
                : null;
        };
        $definition = new ExtensionDefinition(
            'x.wiki',
            '1',
            matcher: new Matcher(ClaimForm::Inline, 'wiki'),
            transform: $transform,
        );
        $typed = $definition->withExporter(
            'markdown',
            static fn (InlineExtension $node, ExportHost $host): string => '[[' . $node->name . '|' . $host->fallback() . ']]',
        );
        $object = $definition->withExporter('markdown', new class implements NodeExporter {
            public function export(TypedNode $node, ExportHost $host): string
            {
                return 'object';
            }
        });
        $doc = Carve::parse("See :wiki[the *page*].\n", new Options(extensions: [$typed]));

        $readonly = (new TypedExports())->markdown($doc, new Options(extensions: [$typed]));

        self::assertNotNull($readonly);
        self::assertSame("See [[x.wiki|the **page**]].\n", $readonly->output);
        self::assertSame($readonly->output, Exports::run('markdown', TypedSources::internal($doc), ['extensions' => [$typed]])->output);
        self::assertSame("See object.\n", (new TypedExports())->markdown($doc, new Options(extensions: [$object]))?->output);
        self::assertSame("See object.\n", Carve::writeTo('markdown', $doc, new Options(extensions: [$object])));
    }

    /**
     * An option the export does not read is refused, as the engine refuses it.
     */
    public function testAnOptionTheExportDoesNotReadIsRefused(): void
    {
        $doc = Carve::parse("Just text.\n");

        self::assertNotNull((new TypedExports())->markdown($doc, null));
        $this->expectExceptionMessage('option maxNodes: unknown option');
        (new TypedExports())->markdown($doc, new Options(maxNodes: 10));
    }

    /**
     * A heading that takes a snippet copy gets a new id, and every reference to the headings is resolved again.
     */
    public function testAHeadingWithASnippetUseIsResolvedAgain(): void
    {
        $doc = Carve::parse("{\$a}: Hello\n\n{\$b}: [Hello][]\n\n# {{ \$a }}\n\n{{ \$b }}\n");

        self::assertSame("# Hello\n\n[Hello](#hello)\n", (new TypedExports())->markdown($doc, null)?->output);
        self::assertSame("# Hello\n\n[Hello](#hello)\n", Carve::writeTo('markdown', $doc));
    }
}
