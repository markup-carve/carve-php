<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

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
     * Where the products of the files before a failing input cannot be written either, both failures are named in order.
     */
    public function failInput(InputError $error): void
    {
        $first = $error->getPrevious();
        if ($first instanceof InputError) {
            $this->fail($first->category, $first->getMessage());
        }
        $this->fail($error->category, $error->getMessage());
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
