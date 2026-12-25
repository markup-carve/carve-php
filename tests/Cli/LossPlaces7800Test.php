<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\CliOptions;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Include\IncludeReplay;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-116, C2-H-205, C2-W-138: `carve render --report-losses` names the places that `Carve::renderWithDiagnostics()` names.
 */
final class LossPlaces7800Test extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}> The path, start and end of each loss.
     */
    public static function sources(): array
    {
        return [
            'heading, list items and cell' => [
                "{data-marker=x}\n= H\n\n-{data-marker=x} a\n-{data-marker=x} b\n\n| a |{data-marker=x} b |\n",
                [
                    '/children/0 1 14',
                    '/children/1/children/0 23 36',
                    '/children/1/children/1 42 55',
                    '/children/2/children/0/children/0/children/1 66 79',
                ],
            ],
            'link definition' => ["[a][r]\n\n[r]: /u {data-marker=x}\n", ['/children/0/children/0 17 30']],
            'outer span first' => [
                "[[a]{data-marker=x}]{data-marker=x}\n",
                ['/children/0/children/0 21 34', '/children/0/children/0/children/0 5 18'],
            ],
            'attribute before a denied destination' => [
                "[[a](javascript:x)]{data-marker=x}\n",
                ['/children/0/children/0 20 33', '/children/0/children/0/children/0/href 5 17'],
            ],
            'attributes before the losses of the content, at every depth' => [
                "{data-marker=x}\n> {data-marker=x}\n> - [[a]{data-marker=x}]{data-marker=x}\n",
                [
                    '/children/0 1 14',
                    '/children/0/children/0 19 32',
                    '/children/0/children/0/children/0/children/0/children/0 59 72',
                    '/children/0/children/0/children/0/children/0/children/0/children/0 43 56',
                ],
            ],
            'term, description, row and cell' => [
                "{data-marker=x}\n: [a]{data-marker=x}\n\n  {data-marker=x}\n  b\n\n"
                    . "| a |{data-marker=x} [b]{data-marker=x} |{data-marker=x}\n",
                [
                    '/children/0 1 14',
                    '/children/0/children/1 22 35',
                    '/children/1 41 54',
                    '/children/2/children/0/children/0 103 116',
                    '/children/2/children/0/children/0/children/1 67 80',
                    '/children/2/children/0/children/0/children/1/children/0/children/0 86 99',
                ],
            ],
            'panels of a figure group' => [
                "::: figure\n{data-marker=x}\n![a](u)\n^ [c]{data-marker=x}\n\n{data-marker=x}\n| t |\n:::\n^ group\n",
                [
                    '/children/0/children/0 12 25',
                    '/children/0/children/0/caption/children/0/children/0 41 54',
                    '/children/0/children/1 58 71',
                ],
            ],
            'captioned code with line options' => [
                "{.line-numbers data-marker=x}\n```php\nx\n```\n^ c [a]{data-marker=x}\n",
                ['/children/0 15 28', '/children/0/caption/children/0/children/1 51 64'],
            ],
            'copy of a snippet authored before the paragraph' => [
                "{\$v}: [b](javascript:b)\n\n{data-marker=x}\nA {{ \$v }}\n",
                ['/children/0/children/0/href 10 22', '/children/1 26 39'],
            ],
            'beside a parse entry' => ["{{ none.crv }}\n\n{data-marker=x}\n= H\n", ['/children/0 0 14', '/children/1 17 30']],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('sources')]
    public function testTheReportNamesThePlacesOfTheApi(string $source, array $expected): void
    {
        $api = $this->losses(Carve::renderWithDiagnostics($source)->diagnostics);
        self::assertSame($expected, array_map(self::place(...), $api));
        self::assertSame($api, $this->losses(Engine::renderWithDiagnostics($source)->diagnostics));

        foreach ([[], ['--strict']] as $flags) {
            $report = $this->report($source, $flags);
            self::assertSame($expected, array_map(self::place(...), $report));
        }
    }

    public function testARenderWithALossRunsOnce(): void
    {
        // The readonly renderer took a second render of a source with a loss.
        $script = 'require $argv[1]; MarkupCarve\Carve\Engine::renderWithDiagnostics("{data-marker=x}\n= H\n");'
            . ' echo (int)class_exists("MarkupCarve\Carve\Html\Typed\ReadonlyHtml", false);';
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        self::assertSame('0', shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' ' . escapeshellarg($autoload)));
    }

    public function testTheAttributeOfAnExtensionPanelNamesThePanelOnBothPaths(): void
    {
        $source = "::: figure\n{data-marker=x}\n```img\n```\n^ c\n:::\n";
        $options = ['extensions' => ['carve.imgFence.img']];
        $results = [
            Carve::renderWithDiagnostics($source, (new CliOptions($options, CliOptions::RENDER))->options),
            Engine::renderWithDiagnostics($source, $options),
        ];
        foreach ($results as $result) {
            $places = array_map(self::place(...), $this->losses($result->diagnostics));
            self::assertSame(['/children/0/children/0 11 41', '/children/0/children/0 12 25'], $places);
        }
    }

    public function testAnIncludeResolverIsAskedOnce(): void
    {
        $calls = 0;
        $resolver = static function (array $request) use (&$calls): array {
            $calls++;

            return ['text' => "{data-marker=x}\n= H\n", 'id' => 'a.crv'];
        };
        $result = Engine::renderWithDiagnostics("{{ a.crv }}\n\n[a]{data-marker=x}\n", ['includes' => ['resolver' => $resolver]]);
        self::assertSame(1, $calls);
        self::assertSame(['a.crv', null], array_map(static fn (Diagnostic $d): ?string => $d->file, $result->diagnostics));
    }

    public function testTheOptionsOfAnIncludeRequestMatchInAnyOrder(): void
    {
        $calls = 0;
        $resolver = static function (array $request) use (&$calls): array {
            $calls++;

            return ['error' => 'not-found'];
        };
        $source = "{{ a.js @code:js @lines:1-1 }}\n\n{data-marker=x}\n= H\n";
        $result = Engine::renderWithDiagnostics($source, ['includes' => ['resolver' => $resolver]]);
        self::assertSame(1, $calls);
        self::assertSame(['/children/0 0 30', '/children/1 33 46'], array_map(self::place(...), $this->losses($result->diagnostics)));
    }

    public function testTheParseEntriesAreLeftOutOnRequest(): void
    {
        $source = str_repeat("{{ a.crv }}\n\n", 101);
        $options = ['includes' => ['resolver' => static fn (array $request): array => ['error' => 'not-found']]];
        $result = Engine::renderWithDiagnostics($source, $options, parseEntries: false);
        self::assertSame(1, $result->suppressedDiagnostics);
        self::assertCount(100, $result->diagnostics);
        self::assertSame(['include-unresolved'], array_values(array_unique(array_column($this->losses($result->diagnostics), 'code'))));
        self::assertCount(100, $this->losses($result->diagnostics));
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function oversized(): array
    {
        return [
            'text' => ['abcdef', ['error' => 'size-exceeded', 'id' => 'a']],
            'not text' => ["abcde\0", ['error' => 'non-text']],
            'within the budget' => ['abc', ['text' => 'abc', 'id' => 'a']],
        ];
    }

    /**
     * @param string $text
     * @param array<string, string> $expected
     */
    #[DataProvider('oversized')]
    public function testAnAnswerOverTheBudgetIsKeptAsItsFailure(string $text, array $expected): void
    {
        $replay = new IncludeReplay(static fn (array $request): array => ['text' => $text, 'id' => 'a']);
        $request = ['path' => 'a', 'options' => [], 'budget' => 5];
        self::assertSame($expected, $replay->resolve($request));
        self::assertSame($expected, $replay->answer($request));
    }

    public function testAUseInTheCaptionOfADegradedIncludeIsReported(): void
    {
        $source = "{{ a.js @code:js }}\n^ {{ \$s }}\n";
        $api = $this->losses(Carve::renderWithDiagnostics($source, new Options(profile: RenderProfile::Comment))->diagnostics);
        self::assertSame(
            [
                'snippet-unresolved /children/0/caption/children/0/children/0 22 30',
                'profile-construct-degraded /children/0 0 30',
            ],
            array_map(static fn (array $loss): string => $loss['code'] . ' ' . self::place($loss), $api),
        );
        self::assertSame($api, $this->losses(Engine::renderWithDiagnostics($source, ['profile' => 'comment'])->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array<string, mixed>>
     */
    private function losses(array $diagnostics): array
    {
        $losses = [];
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic->channel === Channel::RenderLoss) {
                $losses[] = $diagnostic->jsonSerialize();
            }
        }

        return $losses;
    }

    /**
     * @param array<string, mixed> $loss
     */
    private static function place(array $loss): string
    {
        self::assertIsArray($loss['range'] ?? null);

        return implode(' ', [$loss['path'] ?? '-', $loss['range']['startOffset'], $loss['range']['endOffset']]);
    }

    /**
     * @param string $source
     * @param list<string> $flags
     *
     * @return list<array<string, mixed>>
     */
    private function report(string $source, array $flags): array
    {
        [$in, $out, $err] = [fopen('php://memory', 'r+'), fopen('php://memory', 'r+'), fopen('php://memory', 'r+')];
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $source);
        rewind($in);
        $path = tempnam(sys_get_temp_dir(), 'carve-losses-');
        self::assertIsString($path);
        Command::main(['render', ...$flags, '--report-losses', $path, '-'], $in, $out, $err);
        $report = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        unlink($path);
        self::assertIsArray($report);

        return $report['files'][0]['diagnostics'] ?? $report['diagnostics'] ?? $report;
    }
}
