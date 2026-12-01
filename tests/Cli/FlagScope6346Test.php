<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

final class FlagScope6346Test extends TestCase
{
    /**
     * @param array<string> $args
     *
     * @return array{int, string, string}
     */
    private static function callCli(array $args): array
    {
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "# Title\n\nHello *x*.\n");
        rewind($in);
        $code = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testRenderRefusesReportAndTreeFlagsBeforeReading(): void
    {
        foreach (['json', 'positions', 'no-json', 'no-positions'] as $name) {
            foreach ([['render', '--' . $name, 'missing.crv'], ['--' . $name, 'missing.crv']] as $args) {
                self::assertSame(
                    [2, '', "carve[usage]: unknown flag --$name for render\n"],
                    self::callCli($args),
                );
            }
        }
    }

    public function testOwningCommandsKeepTheirFlags(): void
    {
        [$astCode, $ast] = self::callCli(['ast', '--positions', '-']);
        self::assertSame(0, $astCode);
        self::assertStringContainsString('"astVersion"', $ast);
        foreach ([['--tree', '--no-positions', '-'], ['--no-positions', '--tree', '-']] as $args) {
            [$treeCode, $tree] = self::callCli($args);
            self::assertSame(0, $treeCode);
            self::assertStringContainsString('"astVersion"', $tree);
            self::assertStringNotContainsString('"pos"', $tree);
        }
        [$lintTreeCode, $lintTree] = self::callCli(['lint', '--tree', '--no-positions', '-']);
        self::assertSame(0, $lintTreeCode);
        self::assertStringNotContainsString('"pos"', $lintTree);
        self::assertSame(
            [2, '', "carve[usage]: unknown flag --positions for render\n"],
            self::callCli(['--tree', '--no-tree', '--positions', '-']),
        );
        [$lintCode, $lint] = self::callCli(['lint', '--json', '-']);
        self::assertSame(0, $lintCode);
        self::assertStringContainsString('"files"', $lint);
    }
}
