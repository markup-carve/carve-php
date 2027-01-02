<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExtensionExportTest extends TestCase
{
    private static function inline(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'media.embed',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'embed'),
            transform: static function (Claim $claim): ?InlineExtension {
                $core = $claim->typedNode();

                return $core instanceof InlineExtension
                    ? new InlineExtension([], 'media.embed', '1', fallback: $core->children)
                    : null;
            },
        );
    }

    private static function block(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'media.card',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'card'),
            transform: static function (Claim $claim): ?BlockExtension {
                $core = $claim->typedNode();

                return $core instanceof Div ? new BlockExtension([], 'media.card', $core->children, '1') : null;
            },
        );
    }

    /**
     * @return array<string, array{0: \Closure|null, 1: string, 2: list<string>}>
     */
    public static function termExporters(): array
    {
        $dropped = ['markdown-abbreviation-dropped'];

        return [
            'no exporter' => [null, 'A', []],
            'passes the fallback on' => [static fn (TypedNode $node, ExportHost $host): string => $host->fallback(), 'A', []],
            'writes the term into a destination only' => [
                static fn (TypedNode $node, ExportHost $host): string => '[B](/' . $host->fallback() . ')', '[B](/A)', $dropped,
            ],
            'writes more than the term' => [
                static fn (TypedNode $node, ExportHost $host): string => 'the ' . $host->fallback(), 'the A', $dropped,
            ],
            'replaces the term' => [static fn (): string => 'replaced', 'replaced', $dropped],
            'reads the fallback and replaces it' => [
                static fn (TypedNode $node, ExportHost $host): string => strtolower($host->fallback()), 'a', $dropped,
            ],
        ];
    }

    /**
     * @param \Closure|null $exporter
     * @param string $term
     * @param list<string> $codes
     */
    #[DataProvider('termExporters')]
    public function testASpanUsesADefinitionWhereTheExporterReturnsTheTerm(?Closure $exporter, string $term, array $codes): void
    {
        $definition = $exporter === null ? self::inline() : self::inline()->withExporter(ExportTarget::Markdown, $exporter);
        $options = Opts::of(['extensions' => [$definition]]);
        $result = (new MarkdownExporter())->export(Carve::parse("*[A]: x\n\n[:embed[A]]{abbr=x}\n", $options), $options);

        $this->assertSame("<abbr title=\"x\">{$term}</abbr>\n", $result->output);
        $this->assertSame($codes, $result->codes());
    }

    public function testTargetSpecificInlineExportAndCoreFallback(): void
    {
        $url = '//www.youtube.com/embed/dQw4w9WgXcQ?wmode=transparent';
        $definition = self::inline()
            ->withExporter(ExportTarget::Markdown, static fn (TypedNode $node, ExportHost $host): string => '[YouTube](' . $url . ')')
            ->withExporter(ExportTarget::Plain, static fn (TypedNode $node, ExportHost $host): string => $url);
        $tree = Carve::parse('Watch :embed[YouTube].', Opts::of(['extensions' => [$definition]]));

        $this->assertSame("Watch YouTube.\n", (new MarkdownExporter())->export($tree)->output);
        $this->assertSame(
            "Watch [YouTube]($url).\n",
            (new MarkdownExporter())->export($tree, Opts::of(['extensions' => [$definition]]))->output,
        );
        $this->assertSame("Watch $url.\n", (new PlainTextExporter())->export($tree, Opts::of(['extensions' => [$definition]]))->output);
        $this->assertSame(
            "Watch $url.\n",
            (new PlainTextExporter())->export($tree, Opts::of(['extensions' => [new Bundle([$definition])]]))->output,
        );
        $this->assertSame("Watch YouTube.\n", (new AnsiExporter())->export($tree, Opts::of(['extensions' => [$definition]]))->output);
        $otherVersion = self::inline()->withExporter(ExportTarget::Markdown, static fn (): string => 'wrong');
        $otherVersion = new ExtensionDefinition($otherVersion->name, '2', exporters: $otherVersion->exporters);
        $this->assertSame("Watch YouTube.\n", (new MarkdownExporter())->export($tree, Opts::of(['extensions' => [$otherVersion]]))->output);
    }

    public function testAnExporterThatWritesNoContentLeavesTheNextParagraphAlone(): void
    {
        $definition = self::inline()->withExporter(ExportTarget::Markdown, static fn (): string => 'object');
        $options = Opts::of(['extensions' => [$definition]]);
        $tree = Carve::parse("P `A`:embed[x]\n\n`B` and *c*", $options);

        $this->assertSame("P `A`object\n\n`B` and **c**\n", (new MarkdownExporter())->export($tree, $options)->output);
    }

    public function testTheMediaEmbedReproductionHasDifferentTargetOutput(): void
    {
        $url = '//www.youtube.com/embed/dQw4w9WgXcQ?wmode=transparent';
        $definition = new ExtensionDefinition(
            'media.youtube',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'youtube'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension(
                [],
                'media.youtube',
                '1',
                fallback: [new Text($url)],
            ),
        );
        $definition = $definition
            ->withExporter(ExportTarget::Markdown, static fn (TypedNode $node, ExportHost $host): string => '[YouTube](' . $url . ')')
            ->withExporter(ExportTarget::Plain, static fn (TypedNode $node, ExportHost $host): string => $url);
        $tree = Carve::parse(':youtube[dQw4w9WgXcQ]', Opts::of(['extensions' => [$definition]]));

        // carve#7068 (ruled): the `.` of a bare `www.` not after a letter or digit is escaped (CARVE-P11-060 U2).
        $this->assertSame(str_replace('www.', 'www\\.', $url) . "\n", (new MarkdownExporter())->export($tree)->output);
        $this->assertSame("[YouTube]($url)\n", (new MarkdownExporter())->export($tree, Opts::of(['extensions' => [$definition]]))->output);
        $this->assertSame($url . "\n", (new PlainTextExporter())->export($tree, Opts::of(['extensions' => [$definition]]))->output);
    }

    public function testBlockExportMayDelegateToTheCoreFallback(): void
    {
        $definition = self::block()->withExporter(ExportTarget::Markdown, static function (TypedNode $node, ExportHost $host): string {
            return "Title\n\n" . $host->fallback();
        });
        $tree = Carve::parse("::: card\nDetails.\n:::\n", Opts::of(['extensions' => [$definition]]));

        $this->assertSame("Details.\n", (new MarkdownExporter())->export($tree)->output);
        $this->assertSame(
            "Title\n\nDetails.\n",
            (new MarkdownExporter())->export($tree, Opts::of(['extensions' => [$definition]]))->output,
        );
        $this->assertSame("Details.\n", (new PlainTextExporter())->export($tree, Opts::of(['extensions' => [$definition]]))->output);
    }

    public function testStrictLossesOnlyReportsThePathTheExporterWrites(): void
    {
        $definition = self::block()->withExporter(ExportTarget::Markdown, static fn (): string => "Handled\n\n");
        $tree = Carve::parse("::: card\n```=latex\n\\x\n```\n:::\n", Opts::of(['extensions' => [$definition]]));
        $this->assertSame("Handled\n", (new MarkdownExporter())->export($tree, Opts::of([
            'extensions' => [$definition],
            'strictLosses' => true,
        ]))->output);

        $this->expectException(CarveExportError::class);
        (new MarkdownExporter())->export($tree, Opts::of(['strictLosses' => true]));
    }

    public function testExportRegistrationRejectsAnUnknownTarget(): void
    {
        $this->expectException(CarveOptionError::class);
        new ExtensionDefinition('carve.x', '1', exporters: ['html' => static fn (): string => 'x']);
    }
}
