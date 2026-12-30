<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Writer\CarveWriteError;
use Throwable;

/**
 * Standard error of one run. The first failure line opens it (C2-T-039), so the lines before that failure wait for it.
 *
 * @internal
 */
final class ErrorOutput
{
    /**
     * @var list<string>
     */
    private array $waiting = [];

    private bool $open = false;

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
            fwrite($this->stream, $text);
        } else {
            $this->waiting[] = $text;
        }
    }

    public function fail(string $category, string $message): void
    {
        fwrite($this->stream, 'carve[' . $category . ']: ' . $message . "\n");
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
        foreach ($this->waiting as $text) {
            fwrite($this->stream, $text);
        }
        $this->waiting = [];
    }

    /**
     * Writes the last text of the run.
     *
     * @return bool Whether all of it was written.
     */
    public function end(string $text): bool
    {
        $this->flush();

        return @fwrite($this->stream, $text) === strlen($text);
    }
}
