<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 tests/TestCase/CliTest.php::testStrictNonHtmlExitsOneNotFatal.
 */
final class StrictExportParseDiagnosticsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function targets(): array
    {
        return [
            'markdown' => ['markdown', "```\nunclosed\n```\n"],
            'plain' => ['plain', "unclosed\n"],
            'ansi' => ['ansi', "\x1b[97m  unclosed\x1b[0m\n"],
        ];
    }

    #[DataProvider('targets')]
    public function testStrictRenderReportsParseErrorAndKeepsOutput(string $target, string $expected): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "```\nunclosed\n");
        rewind($in);

        $status = Command::main(['render', '--to', $target, '--strict', '-'], $in, $out, $err);
        rewind($out);
        rewind($err);

        self::assertSame(1, $status);
        self::assertSame($expected, stream_get_contents($out));
        self::assertStringContainsString('<stdin>:1:1: error unclosed-code-fence', (string)stream_get_contents($err));
    }

    public function testParseErrorsDoNotConsumeTheRenderLossBudgetOrEnterItsReport(): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "::: box\n```\nx\n");
        rewind($in);

        $status = Command::main(
            ['render', '--to', 'markdown', '--strict', '--report-losses', '-', '--max-render-losses', '1', '-'],
            $in,
            $out,
            $err,
        );
        rewind($out);
        rewind($err);
        $diagnostics = (string)stream_get_contents($err);

        self::assertSame(1, $status);
        self::assertSame("```\nx\n```\n", stream_get_contents($out));
        self::assertStringContainsString('error unclosed-code-fence', $diagnostics);
        self::assertStringContainsString('error unclosed-container-fence', $diagnostics);
        self::assertStringContainsString('warning markdown-container-flattened', $diagnostics);
        self::assertStringContainsString('"diagnostics":[{"code":"markdown-container-flattened"', $diagnostics);
        self::assertStringNotContainsString('"code":"unclosed-code-fence"', $diagnostics);
        self::assertStringContainsString('"suppressed":0', $diagnostics);
    }
}
