<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-065: the merge command takes three file paths, never standard input.
 */
final class PinnedCliLagTest extends TestCase
{
    public function testMergeCommandRefusesStandardInput(): void
    {
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "x\n");
        rewind($in);
        $status = Command::main(['merge', '-'], $in, $out, $err);
        rewind($err);
        self::assertSame(2, $status);
        self::assertStringStartsWith('carve[usage]:', (string)stream_get_contents($err));
    }
}
