<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\TestCase;

/**
 * `fmt --from-ast` checks the JSON as arrays, which are gone before the tree is written (carve#8647).
 */
final class FromAstMemoryTest extends TestCase
{
    public function testDecodedArraysAreNotHeldDuringTheWrite(): void
    {
        $source = str_repeat("a *b* /c/ [d](/u)\n\n", 1_500);
        $file = tempnam(sys_get_temp_dir(), 'carve');
        self::assertIsString($file);
        file_put_contents($file, Carve::encodeTree(Carve::parse($source, null, false)));
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $status = Command::main(['fmt', '--from-ast', $file], $err, $out, $err);
        $peak = memory_get_peak_usage() - $before;

        self::assertSame(0, $status);
        // 13.5 MB; the arrays held during the write made it 23.4 MB.
        self::assertLessThan(18 * 1024 * 1024, $peak);
        rewind($out);
        self::assertSame(rtrim($source) . "\n", stream_get_contents($out));
    }
}
