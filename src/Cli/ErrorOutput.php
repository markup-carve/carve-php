<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Writer\CarveWriteError;
use Throwable;

/**
 * Standard error of one run. The first failure line opens it (C2-T-039), so the lines before that failure wait for it,
 * on disk where they are many.
 *
 * @internal
 */
final class ErrorOutput
{
    /**
     * @var int
     */
    private const MEMORY = 2 * 1024 * 1024;

    /**
     * @var string
     */
    public const RAW_HTML_NOTE = "carve: raw HTML escaped; pass --raw-html to allow it\n";

    private bool $open = false;

    private bool $escapedRawHtml = false;

    private bool $hasProduct = false;

    /**
     * Whether some of the text was lost, on disk or on the stream.
     */
    private bool $isShort = false;

    /**
     * The lines that wait, without those on disk.
     */
    private string $waiting = '';

    /**
     * The first lines that wait, where they are many. Not `php://temp`, which reports no short write when it moves to disk.
     *
     * @var resource|null
     */
    private $disk;

    private int $diskSize = 0;

    /**
     * @var resource
     */
    private $stream;

    /**
     * @param resource $stream
     */
    public function __construct($stream)
    {
        $this->stream = $stream;
    }

    public function write(string $text): void
    {
        if ($this->open) {
            $this->put($text);

            return;
        }
        $this->waiting .= $text;
        if (strlen($this->waiting) <= self::MEMORY) {
            return;
        }
        $this->disk ??= @tmpfile() ?: null;
        $stored = $this->disk === null ? 0 : (int)@fwrite($this->disk, $this->waiting);
        $this->diskSize += $stored;
        $this->waiting = substr($this->waiting, $stored);
        if ($this->waiting !== '') {
            // Without room on disk the order gives way: no line is lost.
            $this->flush();
        }
    }

    /**
     * Text that the run was asked for: a product or a report. `close()` fails the run where it was lost.
     */
    public function product(string $text): void
    {
        $this->hasProduct = true;
        $this->write($text);
    }

    /**
     * C2-H-052: the run escaped raw HTML, which `close()` says once.
     */
    public function noteRawHtml(): void
    {
        $this->escapedRawHtml = true;
    }

    /**
     * Ends the run, failed or not. Every way out passes here, as each of them may write what still waits.
     *
     * @return int The status, 2 where a product or a report was lost.
     */
    public function close(int $status): int
    {
        $this->flush();
        if ($this->hasProduct && $this->isShort) {
            $this->fail('output-unwritable', 'standard error: cannot be written');
            $status = 2;
        }
        if ($this->escapedRawHtml) {
            $this->put(self::RAW_HTML_NOTE);
        }

        return $status;
    }

    public function fail(string $category, string $message): void
    {
        $this->put('carve[' . $category . ']: ' . $message . "\n");
        $this->flush();
    }

    /**
     * Writes the failure that ended the run.
     *
     * @throws \Throwable For a defect, which has no category.
     *
     * @return int The status of the run.
     */
    public function failWith(Throwable $error): int
    {
        // The products before a failure are still written, so an unwritable output comes second to that failure.
        $first = $error instanceof InputError && $error->category === 'output-unwritable' ? $error->getPrevious() : null;
        if ($first !== null) {
            $this->failWith($first);
        }
        $category = match (true) {
            $error instanceof CarveOptionError, $error instanceof UsageError => 'usage',
            $error instanceof InputError => $error->category,
            $error instanceof CarveInputError => 'input-invalid',
            // C2-W-134
            $error instanceof CarveWriteError => 'writer-refused',
            default => throw $error,
        };
        $this->fail($category, $error->getMessage());

        return $category === 'writer-refused' ? 1 : 2;
    }

    /**
     * Ends the wait: the run has failed, or cannot fail any more.
     */
    public function flush(): void
    {
        $this->open = true;
        if ($this->disk !== null) {
            rewind($this->disk);
            // stream_copy_to_stream() writes nothing from a file to one opened for appending, as `2>>log` does.
            while (is_string($text = @fread($this->disk, 65536)) && $text !== '') {
                $this->put($text);
                $this->diskSize -= strlen($text);
            }
            $this->isShort = $this->diskSize !== 0 || $this->isShort;
            $this->disk = null;
        }
        $this->put($this->waiting);
        $this->waiting = '';
    }

    /**
     * Writes the last text of the run.
     *
     * @return bool Whether all of it was written, and all text before it.
     */
    public function end(string $text): bool
    {
        $this->flush();
        $this->put($text);

        return !$this->isShort;
    }

    private function put(string $text): void
    {
        $this->isShort = @fwrite($this->stream, $text) !== strlen($text) || $this->isShort;
    }
}
