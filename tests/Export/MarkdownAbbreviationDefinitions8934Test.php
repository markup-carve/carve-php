<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\ExportLossCode;
use MarkupCarve\Carve\Export\ExportText;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-084: the Markdown export writes no abbreviation definition, and reports one that no `<abbr>` carries.
 */
final class MarkdownAbbreviationDefinitions8934Test extends TestCase
{
    /**
     * @var string
     */
    private const CODE = 'markdown-abbreviation-dropped';

    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{0: int, 1: int}>}>
     */
    public static function documents(): array
    {
        return [
            'CC-9610' => [
                "*[CPU]: central processing unit\n\nCPU\n",
                "<abbr title=\"central processing unit\">CPU</abbr>\n",
                [],
            ],
            'CC-9611' => ["*[CPU]: central processing unit\n\nx\n", "x\n", [[0, 31]]],
            'CC-9612' => [
                "CPU\n\n*[CPU]: central processing unit\n\nx\n",
                "<abbr title=\"central processing unit\">CPU</abbr>\n\nx\n",
                [],
            ],
            'CC-9613' => ["*[A]: x\n*[A]: y\n\nA\n", "<abbr title=\"x\">A</abbr>\n", [[8, 15]]],
            'CC-9614' => ["*[A]: x\n\n[B]{abbr=x}\n", "<abbr title=\"x\">B</abbr>\n", [[0, 7]]],
            'CC-9716: a span of the same key and text' => ["*[A]: x\n\n[A]{abbr=x}\n", "<abbr title=\"x\">A</abbr>\n", []],
            'a span around the term in a mark' => ["[*A*]{abbr=x}\n\n*[A]: x\n", "<abbr title=\"x\">**A**</abbr>\n", []],
            'a span around the term in a link' => ["*[A]: x\n\n[[A](/u)]{abbr=x}\n", "<abbr title=\"x\">[A](/u)</abbr>\n", []],
            'a span around the term in an extension' => ["*[A]: x\n\n[:kbd[A]]{abbr=x}\n", "<abbr title=\"x\">A</abbr>\n", []],
            'a span with another expansion' => ["*[A]: x\n\n[A]{abbr=y}\n", "<abbr title=\"y\">A</abbr>\n", [[0, 7]]],
            'a span around more than the term' => ["*[A]: x\n\n[the A]{abbr=x}\n", "<abbr title=\"x\">the A</abbr>\n", [[0, 7]]],
            'a span around the term twice' => ["*[A]: x\n\n[A A]{abbr=x}\n", "<abbr title=\"x\">A A</abbr>\n", [[0, 7]]],
            'a span around the term with a missing reference' => [
                "*[A]: x\n\n[[A][u]]{abbr=x}\n",
                "<abbr title=\"x\">[A\\][u\\]</abbr>\n",
                [[0, 7]],
            ],
            'CC-9717: a span around a note with the term' => [
                "*[A]: x\n\n[*^[A]*]{abbr=x}\n",
                "<abbr title=\"x\">**[^1]**</abbr>\n\n[^1]: A\n",
                [[0, 7]],
            ],
            'a repeated definition with the same text' => ["*[A]: x\n*[A]: x\n\nA\n", "<abbr title=\"x\">A</abbr>\n", []],
            'a use in a note alone' => [
                "*[A]: x\n\nb[^n]\n\n[^n]: A\n",
                "b[^n]\n\n[^n]: <abbr title=\"x\">A</abbr>\n",
                [],
            ],
            'a definition alone' => ["*[A]: x\n", '', [[0, 7]]],
            'between two lists' => ["- a\n\n*[A]: x\n\n- b\n", "- a\n\n* b\n", [[5, 12]]],
        ];
    }

    /**
     * @param string $source
     * @param string $output
     * @param list<array{0: int, 1: int}> $ranges
     */
    #[DataProvider('documents')]
    public function testADefinitionIsLeftOutAndReportedWhereNothingUsesIt(string $source, string $output, array $ranges): void
    {
        $parsed = Carve::parse($source);
        foreach ([$parsed, Carve::decodeTree(Carve::encodeTree($parsed))] as $tree) {
            $result = (new MarkdownExporter())->export($tree);

            self::assertSame($output, $result->output);
            $found = [];
            foreach ($result->diagnostics as $loss) {
                self::assertSame(self::CODE, $loss->code->value);
                self::assertSame(Severity::Warning, $loss->severity);
                self::assertSame(Channel::RenderLoss, $loss->channel);
                $found[] = [$loss->range?->startOffset, $loss->range?->endOffset];
            }
            self::assertSame($ranges, $found);
        }
    }

    public function testAnUnusedDefinitionFailsUnderStrictLosses(): void
    {
        $exporter = new MarkdownExporter();
        $strict = new Options(strictLosses: true);

        self::assertSame("<abbr title=\"x\">A</abbr>\n", $exporter->export(Carve::parse("*[A]: x\n\nA\n"), $strict)->output);
        self::assertSame("<abbr title=\"x\">A</abbr>\n", $exporter->export(Carve::parse("*[A]: x\n\n[A]{abbr=x}\n"), $strict)->output);
        $allowed = new Options(strictLosses: true, allowLosses: [ExportLossCode::MarkdownAbbreviationDropped]);
        self::assertSame("b\n", $exporter->export(Carve::parse("*[A]: x\n\nb\n"), $allowed)->output);

        $this->expectException(CarveExportError::class);
        $exporter->export(Carve::parse("*[A]: x\n\nb\n"), $strict);
    }

    public function testADefinitionWhoseUsesStandPastTheBudgetIsReported(): void
    {
        $long = str_repeat('x', ExportText::DERIVED_TEXT_BYTES + 1);
        $result = (new MarkdownExporter())->export(Carve::parse("*[A]: {$long}\n\nA\n"));

        self::assertSame("A\n", $result->output);
        self::assertSame([self::CODE, 'derived-text-budget'], $result->codes());
    }

    public function testASpanPastTheBudgetUsesNoDefinition(): void
    {
        $long = str_repeat('x', ExportText::DERIVED_TEXT_BYTES + 1);
        $result = (new MarkdownExporter())->export(Carve::parse("*[A]: {$long}\n\n[A]{abbr={$long}}\n"));

        self::assertSame("A\n", $result->output);
        self::assertSame([self::CODE, 'derived-text-budget'], $result->codes());
    }

    /**
     * C2-H-205: the record keeps the first losses in the order the export reaches their constructs.
     */
    public function testTheLossStandsWhereTheDefinitionStands(): void
    {
        $result = (new MarkdownExporter())->export(Carve::parse("{.a}\nx\n\n*[A]: x\n\n*[B]: y\n\n{.b}\nB\n"));

        self::assertSame(
            ['markdown-attributes-dropped', self::CODE, 'markdown-attributes-dropped'],
            $result->codes(),
        );
        self::assertSame('/children/1', $result->diagnostics[1]->path);
    }

    public function testAnIncludedDefinitionIsReportedInItsFile(): void
    {
        $tree = $this->withInclude("*[A]: top\n\n{{ part.crv }}\n\nA\n", "*[A]: part\n\nb\n");
        $result = (new MarkdownExporter())->export($tree);

        self::assertSame("b\n\n<abbr title=\"top\">A</abbr>\n", $result->output);
        self::assertSame([self::CODE], $result->codes());
        self::assertSame('part.crv', $result->diagnostics[0]->file);
    }

    /**
     * C2-H-205: an entry past `maxLosses` is counted, and fails `strictLosses`.
     */
    public function testTheCapCountsTheEntriesItLeavesOut(): void
    {
        $tree = Carve::parse("*[A]: x\n*[B]: x\n*[C]: x\n\nb\n");
        $result = (new MarkdownExporter())->export($tree, new Options(maxLosses: 1));

        self::assertSame(['/children/0'], array_column($result->diagnostics, 'path'));
        self::assertSame(2, $result->suppressedDiagnostics);

        try {
            (new MarkdownExporter())->export($tree, new Options(maxLosses: 0, strictLosses: true));
            self::fail('Expected the strict export to fail');
        } catch (CarveExportError $error) {
            self::assertSame([[], 3], [$error->diagnostics, $error->suppressedDiagnostics]);
        }
    }

    private function withInclude(string $source, string $included): Document
    {
        $resolver = static fn (array $request): array => ['text' => $included, 'id' => $request['path']];

        return Carve::parse($source, Opts::of(['includes' => ['resolver' => $resolver]]));
    }
}
