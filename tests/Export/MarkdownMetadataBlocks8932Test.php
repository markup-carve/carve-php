<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\ExportLossCode;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-086: the Markdown export writes the leading frontmatter, and reports every other metadata block it leaves out.
 */
final class MarkdownMetadataBlocks8932Test extends TestCase
{
    /**
     * @var string
     */
    private const CODE = 'markdown-metadata-dropped';

    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{0: int, 1: int}>}>
     */
    public static function documents(): array
    {
        return [
            'CC-9615' => [
                "---\nx: 1\n---\n\nText.\n\n---yaml\na: b\n---\n\nMore.\n",
                "---\nx: 1\n---\n\nText.\n\nMore.\n",
                [[21, 37]],
            ],
            'CC-9616' => ["Text.\n\n---yaml\na: b\n---\n\nMore.\n", "Text.\n\nMore.\n", [[7, 23]]],
            'CC-9617' => [
                "Text.\n\n---yaml\na: b\n---\n\nMore.\n\n---toml\nc = 1\n---\n",
                "Text.\n\nMore.\n",
                [[7, 23], [32, 49]],
            ],
            'CC-9619' => ["---\nx: 1\n---\n\nText.\n", "---\nx: 1\n---\n\nText.\n", []],
            'CC-9620' => ["Text.\n\n{#ch1}\n---yaml\na: b\n---\n\nMore.\n", "Text.\n\nMore.\n", [[7, 30]]],
            'behind a comment' => ["%% c\n\n---yaml\na: b\n---\n\nx\n", "x\n", [[6, 22]]],
            'directly behind the frontmatter' => [
                "---\nx: 1\n---\n\n---yaml\na: b\n---\n",
                "---\nx: 1\n---\n",
                [[14, 30]],
            ],
            'between two lists' => ["- a\n\n---yaml\na: b\n---\n\n- b\n", "- a\n\n* b\n", [[5, 21]]],
        ];
    }

    /**
     * @param string $source
     * @param string $output
     * @param list<array{0: int, 1: int}> $ranges
     */
    #[DataProvider('documents')]
    public function testABlockThatIsNoLeadingFrontmatterIsLeftOutAndReported(string $source, string $output, array $ranges): void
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

    public function testALaterBlockFailsUnderStrictLosses(): void
    {
        $exporter = new MarkdownExporter();
        $tree = Carve::parse("---\nx: 1\n---\n\nText.\n\n---yaml\na: b\n---\n");

        $allowed = new Options(strictLosses: true, allowLosses: [ExportLossCode::MarkdownMetadataDropped]);
        self::assertSame("---\nx: 1\n---\n\nText.\n", $exporter->export($tree, $allowed)->output);

        try {
            $exporter->export($tree, new Options(strictLosses: true));
            self::fail('Expected the strict export to fail');
        } catch (CarveExportError $error) {
            self::assertSame([Severity::Error], array_column($error->diagnostics, 'severity'));
        }
    }

    /**
     * CC-9618: the command line writes no file and names the block as an error (C2-H-130).
     */
    public function testTheCommandLineFailsUnderStrictLosses(): void
    {
        [$status, $out, $err] = self::carve(
            ['render', '--to', 'markdown', '--strict-losses'],
            "---\nx: 1\n---\n\nText.\n\n---yaml\na: b\n---\n\nMore.\n",
        );

        self::assertSame([1, ''], [$status, $out]);
        self::assertStringStartsWith('carve[render-loss]: ', $err);
        self::assertStringContainsString("\n<stdin>:7:1: error " . self::CODE . ' ', $err);

        $allowed = ['render', '--to', 'markdown', '--strict-losses', '--allow-loss', self::CODE];
        self::assertSame([0, "Text.\n", ''], self::carve($allowed, "Text.\n\n---yaml\na: b\n---\n"));
    }

    /**
     * CC-9621: no block of an included file is metadata of the document, also where the include stands first.
     */
    public function testTheBlocksOfAnIncludedFileAreReportedInTheirFile(): void
    {
        $included = "---\nt: c\n---\n\nChapter.\n\n---yaml\nz: 1\n---\n";
        foreach (["Top.\n\n{{ c.crv }}\n" => "Top.\n\nChapter.\n", "{{ c.crv }}\n" => "Chapter.\n"] as $source => $output) {
            $result = (new MarkdownExporter())->export($this->withInclude($source, $included));

            self::assertSame($output, $result->output);
            self::assertSame([self::CODE, self::CODE], $result->codes());
            self::assertSame(['c.crv', 'c.crv'], array_column($result->diagnostics, 'file'));
            self::assertSame([0, 24], array_map(static fn ($loss) => $loss->range?->startOffset, $result->diagnostics));
        }
    }

    /**
     * A repeated definition is not written, and a note inside it only where a snippet refers to that note.
     */
    public function testABlockInsideARepeatedNoteIsReportedOnce(): void
    {
        $files = [
            'define.crv' => "{\$s}: x[^1]\n\n[^1]: note B\n\n    {{ c.crv }}\n",
            'c.crv' => "---\nt: c\n---\n\nChapter.\n",
        ];
        $resolver = static fn (array $request): array => ['text' => $files[$request['path']], 'id' => $request['path']];
        $options = Opts::of(['includes' => ['resolver' => $resolver]]);
        $repeated = (new MarkdownExporter())->export(
            Carve::parse("a[^n]\n\n[^n]: one\n\n[^n]: two\n\n    {{ c.crv }}\n", $options),
        );
        $nested = (new MarkdownExporter())->export(
            Carve::parse("a[^1] {{ \$s }}\n\n[^1]: note A\n\n[^1]: lost\n\n    {{ define.crv }}\n", $options),
        );

        self::assertSame("a[^n]\n\n[^n]: one\n", $repeated->output);
        self::assertSame([self::CODE], $repeated->codes());
        self::assertSame('/children/2/children/1/children/0', $repeated->diagnostics[0]->path);
        self::assertSame('c.crv', $repeated->diagnostics[0]->file);
        self::assertStringContainsString('Chapter.', $nested->output);
        self::assertSame([self::CODE], $nested->codes());
    }

    /**
     * C2-N-091: a snippet use makes the export write a copy of the tree, whose first child is still the frontmatter.
     */
    public function testAnExpandedSnippetKeepsTheLeadingFrontmatter(): void
    {
        $source = "---\nx: 1\n---\n\n{\$s}: Body\n\n{{ \$s }}\n\n---yaml\na: b\n---\n";
        $result = (new MarkdownExporter())->export(Carve::parse($source));

        self::assertSame("---\nx: 1\n---\n\nBody\n", $result->output);
        self::assertSame([self::CODE], $result->codes());
        self::assertSame('/children/3', $result->diagnostics[0]->path);
    }

    /**
     * C2-H-129: a block outside the profile is reported once, as degraded.
     */
    public function testABlockOutsideTheProfileIsReportedOnce(): void
    {
        $options = Opts::of(['profile' => 'comment']);
        $result = (new MarkdownExporter())->export(Carve::parse("Text.\n\n---yaml\na: b\n---\n"), $options);

        self::assertSame("Text.\n", $result->output);
        self::assertSame(['profile-construct-degraded'], $result->codes());
    }

    /**
     * @param array<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private static function carve(array $args, string $input): array
    {
        $spec = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', ...$args], $spec, $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    private function withInclude(string $source, string $included): Document
    {
        $resolver = static fn (array $request): array => ['text' => $included, 'id' => $request['path']];

        return Carve::parse($source, Opts::of(['includes' => ['resolver' => $resolver]]));
    }
}
