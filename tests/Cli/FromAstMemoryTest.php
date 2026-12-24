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
        $paragraph = "a *b* /c/ [d](/u)\n\n";
        // The classes the command loads do not count.
        self::write($paragraph);
        $source = str_repeat($paragraph, 1_500);
        [$output, $peak] = self::write($source);

        self::assertSame(rtrim($source) . "\n", $output);
        // 10.2 MB; the arrays held during the write made it 18.6 MB.
        self::assertLessThan(14 * 1024 * 1024, $peak);
    }

    /**
     * @return array{string|false, int} The output and the memory the command took at its peak.
     */
    private static function write(string $source): array
    {
        $file = tempnam(sys_get_temp_dir(), 'carve');
        self::assertIsString($file);
        try {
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
            rewind($out);

            return [stream_get_contents($out), $peak];
        } finally {
            unlink($file);
        }
    }
}
