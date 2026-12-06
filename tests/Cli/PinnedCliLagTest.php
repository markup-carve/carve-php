<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

/**
 * The new C2-T-066 merge command remains a pin lag until PHP offers it.
 */
final class PinnedCliLagTest extends TestCase
{
    public function testMergeCommandRemainsUnavailable(): void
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
        self::assertNotSame(0, $status, 'merge now succeeds: remove the pin lag');
        self::assertStringContainsString('merge: cannot be read', (string)stream_get_contents($err));
    }
}
