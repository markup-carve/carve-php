<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Cli\CliOptions;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Lint\Linter;
use MarkupCarve\Carve\LintResult;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lint always reports parse-channel codes, counts them under the include cap (C2-T-024), and refuses them in `rules`.
 */
final class ParseRulesTest extends TestCase
{
    public function testTheCapCountsTheIncludeFailuresItHoldsBack(): void
    {
        $source = '';
        for ($i = 1; $i <= 100; $i++) {
            $source .= "{{ m$i.crv }}\n\n";
        }
        $source .= "{{ ../x.crv }}\n";
        $options = self::missing();
        $result = (new CarveEngine($options))->lintWithDiagnostics($source);

        self::assertSame(array_fill(0, 100, 'include-not-found'), $result->codes());
        self::assertSame(1, $result->suppressedDiagnostics);
        self::assertSame(1, $result->jsonSerialize()['suppressedDiagnostics']);
        self::assertEquals($result->diagnostics, Carve::lint($source, $options));
        self::assertEquals($result, (new CarveEngine())->lintWithDiagnostics(Carve::prepareLint($source, $options)));
    }

    #[DataProvider('includeCounts')]
    public function testTheCountIsWhatPassesTheCap(int $includes, int $suppressed): void
    {
        $source = str_repeat("{{ a.crv }}\n\n", $includes);
        foreach (['include-not-found' => self::missing(), 'include-no-resolver' => new Options()] as $code => $options) {
            $result = (new CarveEngine($options))->lintWithDiagnostics($source);
            self::assertSame(array_fill(0, $includes - $suppressed, $code), $result->codes());
            self::assertSame($suppressed, $result->suppressedDiagnostics);
        }
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function includeCounts(): array
    {
        return ['at the cap' => [100, 0], 'one past' => [101, 1], 'far past' => [250, 150]];
    }

    public function testACleanDocumentSuppressesNothing(): void
    {
        self::assertEquals(new LintResult([], 0), (new CarveEngine())->lintWithDiagnostics("Text.\n"));
        self::assertEquals(new LintResult([], 0), (new CarveEngine(self::missing()))->lintWithDiagnostics("Text.\n"));
    }

    #[DataProvider('parseCodes')]
    public function testAParseCodeIsNoRule(string $code): void
    {
        $calls = [
            static fn (): Options => new Options(rules: [$code => RuleState::Off]),
            static fn (): array => Linter::lint("Text.\n", ['rules' => [$code => 'off']]),
            static fn (): CliOptions => new CliOptions(['rules' => [$code => 'off']], CliOptions::LINT),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail($code . ' must be refused');
            } catch (CarveOptionError $error) {
                self::assertSame('option rules: invalid rule ' . $code, $error->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function parseCodes(): iterable
    {
        foreach (Tables::DIAGNOSTICS as $code => $row) {
            if ($row[1] === 'parse') {
                yield $code => [$code];
            }
        }
    }

    public function testTheCommandLineReportsTheCount(): void
    {
        $dir = sys_get_temp_dir() . '/carve-lint-cap-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $file = $dir . '/a.crv';
        file_put_contents($file, str_repeat("{{ gone.crv }}\n\n", 103));
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'lint', '--json', $file];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $report = json_decode((string)stream_get_contents($pipes[1]), true);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);

        self::assertIsArray($report, (string)$errors);
        self::assertCount(100, $report['files'][0]['diagnostics']);
        self::assertSame(3, $report['files'][0]['suppressed']);
    }

    private static function missing(): Options
    {
        return Opts::of([

            'includes' => static fn (array $request): array => [
                'error' => $request['path'] === '../x.crv' ? 'outside-root' : 'not-found',
            ],
        ]);
    }
}
