<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use PHPUnit\Framework\TestCase;

/**
 * Closing the tree needs the memory that resolving its references took.
 */
final class ReferenceMemoryTest extends TestCase
{
    public function testManyReferencesToHeadingsFitTheDefaultMemoryLimit(): void
    {
        $program = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$source = "";'
            . 'for ($i = 0; $i < 17500; $i++) { $source .= "= Heading number $i\n\n[see it][Heading number $i]\n\n"; }'
            . 'echo count(MarkupCarve\Carve\Carve::parse($source)->children);';
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $program], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
        self::assertSame('35000', $output);
    }
}
