<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\ErrorOutput;
use MarkupCarve\Carve\Cli\InputError;
use MarkupCarve\Carve\Cli\OutputFile;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Text that waits on disk and cannot be read back is lost. A stream opened only for writing stands for the bad disk.
 */
final class StagedReadTest extends TestCase
{
    public function testAProductThatCannotBeReadBackIsNotWritten(): void
    {
        if (!file_exists('/dev/stderr')) {
            self::markTestSkipped('needs /dev/stderr');
        }
        $log = new ErrorOutput($this->stream('php://memory', 'r+'));
        $output = new OutputFile('/dev/stderr', [], $this->stream('php://memory', 'r'), $log);
        (new ReflectionProperty($output, 'products'))->setValue($output, $this->stream('/dev/null', 'w'));
        $output->write("text\n");

        $this->expectExceptionObject(new InputError('/dev/stderr: cannot be written', 'output-unwritable'));
        $output->finish();
    }

    public function testAProductLostInTheQueueFailsTheRun(): void
    {
        self::assertSame(2, $this->spilled(true)->close(0));
    }

    public function testDiagnosticsLostInTheQueueKeepTheStatus(): void
    {
        self::assertSame(1, $this->spilled(false)->close(1));
    }

    public function testTheLastTextIsNotCompleteWhereTheQueueLostText(): void
    {
        self::assertFalse($this->spilled(false)->end("report\n"));
    }

    private function spilled(bool $isProduct): ErrorOutput
    {
        $log = new ErrorOutput($this->stream('php://memory', 'r+'));
        (new ReflectionProperty($log, 'disk'))->setValue($log, $this->stream('/dev/null', 'w'));
        $text = str_repeat('x', 3 * 1024 * 1024);
        $isProduct ? $log->product($text) : $log->write($text);

        return $log;
    }

    /**
     * @return resource
     */
    private function stream(string $path, string $mode)
    {
        $stream = fopen($path, $mode);
        self::assertIsResource($stream);

        return $stream;
    }
}
