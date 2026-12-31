<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use PHPUnit\Framework\TestCase;

/**
 * An import whose tree text is large runs where the temporary folder takes no file, and says nothing about it.
 */
final class JsonParkTempFolderTest extends TestCase
{
    public function testALargeTreeTextStaysOnTheHeapWithoutANotice(): void
    {
        $code = <<<'PHP'
            require $argv[1];
            $text = str_repeat('a', 2 * 1024 * 1024);
            $parked = new MarkupCarve\Carve\Import\JsonPark($text);
            echo $text === '' && $parked->take() === str_repeat('a', 2 * 1024 * 1024) ? 'whole' : 'lost';
            PHP;
        $command = [
            PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'log_errors=0',
            '-d', 'sys_temp_dir=/carve-no-such-folder', '-r', $code, dirname(__DIR__, 2) . '/vendor/autoload.php',
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
        proc_close($process);

        self::assertSame(['whole', ''], $output);
    }
}
