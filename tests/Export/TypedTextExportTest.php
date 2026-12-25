<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Export\Typed\TypedTextExport;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\EngineExportOracle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TypedTextExportTest extends TestCase
{
    use EngineExportOracle;

    /**
     * Every clause case and example writes the bytes and the losses of the engine export.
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
            if ($id === self::TOO_DEEP) {
                self::assertRefusedAsTooDeep(static fn (): mixed => (new TypedExports())->text($doc, null, ExportTarget::Plain));

                continue;
            }
            foreach ([ExportTarget::Plain, ExportTarget::Ansi] as $target) {
                $typed = (new TypedExports())->text($doc, null, $target);
                self::assertNotNull($typed, $target->value . ' ' . $id);
                if ($this->assertEngineExportDigest($typed, $target->value . ' ' . $id)) {
                    $taken++;
                }
            }
        }
        self::assertGreaterThan(3000, $taken);
    }

    /**
     * One run writes the document as the engine's Text does.
     */
    public function testOneRunWritesTheText(): void
    {
        $doc = Carve::parse("Some *strong* text.\n");

        self::assertSame("Some strong text.\n", (new TypedTextExport(EngineOptions::from([]), ExportTarget::Plain))->export($doc));
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Options|null}>
     */
    public static function documents(): array
    {
        $doc = "# Title\n\nSome *strong* _em_ `code` [link](http://e.com) and \"quotes\" -- dash.\n\n## Next\n\n"
            . "> quoted\n> more\n\n- a\n- [x] done\n  1. inner\n\n```php \"t.php\"\n<?php\n```\n^ Code #: here\n\n***\n\n"
            . "| a | b |\n| 1 | 2 |\n\n:: term\n: description\n\n::: note \"Heads up\"\nbody[^n]\n:::\n\n[^n]: The note.\n";

        return [
            'defaults' => [$doc, null],
            'plain typography' => [$doc, new Options(smartTypography: false)],
            'max losses' => [$doc, new Options(maxLosses: 3)],
        ];
    }

    #[DataProvider('documents')]
    public function testThePublicExportersReadTheReadonlyNodes(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        $plain = (new TypedExports())->text($doc, $options, ExportTarget::Plain);
        $ansi = (new TypedExports())->text($doc, $options, ExportTarget::Ansi);

        self::assertNotNull($plain);
        self::assertNotNull($ansi);
        self::assertSame($this->engineExport('plain')['output'], $plain->output);
        self::assertSame($this->engineExport('ansi')['output'], $ansi->output);
        self::assertSame($plain->output, (new PlainTextExporter())->write($doc, $options));
        self::assertSame(
            $this->engineExport('ansi without colors')['output'],
            (new AnsiExporter(false))->write($doc, $options),
        );
    }

    /**
     * A node the export records a loss for is written with the loss, and an option the text exports do not read is
     * refused, as the engine path does.
     */
    public function testLossesAndRefusedOptionsMatchTheEnginePath(): void
    {
        $raw = Carve::parse("```=html\n<b>x</b>\n```\n");

        $plain = (new TypedExports())->text($raw, null, ExportTarget::Plain);
        self::assertNotNull($plain);
        self::assertSame(['raw-format-dropped'], $plain->codes());
        self::assertSame($this->engineExport()['diagnostics'], self::exportJson($plain)['diagnostics']);
        self::assertSame(['raw-format-dropped'], (new PlainTextExporter())->export($raw)->codes());
        self::assertNotNull((new TypedExports())->text($raw, null, ExportTarget::Ansi));

        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('option headingShift: not read by the plain export');
        (new TypedExports())->text($raw, new Options(headingShift: 1), ExportTarget::Plain);
    }

    /**
     * A tree of `decodeTree()` has no parse, and the readonly export resolves it again.
     */
    public function testATreeWithoutAParseIsResolvedAgain(): void
    {
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse("Some text.\n")));

        self::assertSame("Some text.\n", (new TypedExports())->text($doc, null, ExportTarget::Plain)?->output);
        self::assertSame("Some text.\n", (new PlainTextExporter())->write($doc));
    }

    /**
     * The export resolves a parse() result with the ids of its parse, so any heading id mode takes the readonly path.
     */
    public function testAnyHeadingIdModeTakesTheReadonlyPath(): void
    {
        foreach (HeadingIds::cases() as $mode) {
            $doc = Carve::parse("# Héllo\n\nSee </#Hello> and [Héllo][].\n", new Options(headingIds: $mode));

            $typed = (new TypedExports())->text($doc, null, ExportTarget::Plain);

            self::assertNotNull($typed, $mode->value);
            self::assertSame($this->engineExport($mode->value)['output'], $typed->output, $mode->value);
        }
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Options|null}>
     */
    public static function engineCases(): array
    {
        $abbr = "The HTML spec and HTML again.\n\n*[HTML]: Hyper Text Markup Language\n\nA [SQL]{abbr=\"Structured\"} term.\n";
        $mixed = "::: note \"A *strong* title\"\nBody `raw`{=html} and {>>a comment<<} here.\n:::\n\n"
            . "| a |  |\n|---|---|\n| wide ||\n\n{{missing.crv}}\n\n[x](javascript:alert) and [y](https://e.com)\n";
        $snippet = "{{> greet}}\n\n::: snippet greet\nHello *there*.\n:::\n";

        return [
            'abbreviations' => [$abbr, null],
            'losses' => [$mixed, null],
            'url policy and cap' => [$mixed, new Options(urlPolicy: new UrlPolicy(allow: ['https']), maxLosses: 1)],
            'snippet' => [$snippet, null],
            'article profile' => [$mixed, new Options(profile: RenderProfile::Article)],
            'comment profile' => [$mixed . $abbr, new Options(profile: RenderProfile::Comment)],
            'minimal profile' => [$mixed, new Options(profile: RenderProfile::Minimal)],
        ];
    }

    #[DataProvider('engineCases')]
    public function testOutputAndLossesMatchTheEnginePath(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        foreach ([ExportTarget::Plain, ExportTarget::Ansi] as $target) {
            $typed = (new TypedExports())->text($doc, $options, $target);

            self::assertNotNull($typed);
            $this->assertEngineExport($typed, $target->value, $target->value);
        }
    }

    /**
     * Under `strictLosses` a loss is the export error, with the losses of the engine path.
     */
    public function testStrictLossesThrowsTheExportError(): void
    {
        $doc = Carve::parse("Some `raw`{=html} text.\n");

        try {
            (new TypedExports())->text($doc, new Options(strictLosses: true), ExportTarget::Plain);
            self::fail('no export error');
        } catch (CarveExportError $error) {
            self::assertSame(['raw-format-dropped'], array_map(static fn ($d): string => $d->code->value, $error->diagnostics));
        }
    }

    /**
     * A registered extension's plain and ANSI exporters get the readonly node and the core output as the fallback.
     */
    public function testAnExtensionExporterReadsTheReadonlyNode(): void
    {
        $transform = static function (Claim $claim): ?InlineExtension {
            $core = $claim->typedNode();

            return $core instanceof InlineExtension
                ? new InlineExtension([], 'x.wiki', '1', fallback: $core->children)
                : null;
        };
        $matcher = new Matcher(InlineExtensionForm::Inline, 'wiki');
        $definition = (new ExtensionDefinition('x.wiki', '1', matcher: $matcher, transform: $transform))
            ->withExporter(ExportTarget::Plain, static fn (InlineExtension $n, ExportHost $host): string => '[[' . $host->fallback() . ']]')
            ->withExporter(ExportTarget::Ansi, static fn (InlineExtension $node, ExportHost $host): string => $host->target->value);
        $options = new Options(extensions: [$definition]);
        $doc = Carve::parse("See :wiki[the *page*].\n", $options);

        self::assertSame("See [[the page]].\n", (new PlainTextExporter())->write($doc, $options));
        self::assertSame("See ansi.\n", (new AnsiExporter(false))->write($doc, $options));
        self::assertSame(
            $this->engineExport()['output'],
            (new TypedExports())->text($doc, $options, ExportTarget::Plain)?->output,
        );
    }
}
