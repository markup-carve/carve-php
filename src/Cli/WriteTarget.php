<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * Where a run writes its product or a report. Made before the run opens any file: PHP gives the number of a stream that
 * is closed to the next file it opens, and the path would then lead there.
 *
 * @internal
 */
final readonly class WriteTarget
{
    /**
     * What `fopen()` takes, or null for a stream that is closed.
     */
    private ?string $path;

    public function __construct(public string $given)
    {
        $path = (new FilePath($given, 'php://stdout'))->writable();
        $isClosed = str_starts_with($path, 'php://') && @fopen($path, 'wb') === false;
        $this->path = $isClosed ? null : $path;
    }

    /**
     * @return resource|false
     */
    public function open()
    {
        return $this->path === null || $this->path === '' ? false : @fopen($this->path, 'wb');
    }

    /**
     * @return bool Whether all of the text was written.
     */
    public function write(string $text): bool
    {
        $stream = $this->open();

        return $stream !== false && @fwrite($stream, $text) === strlen($text);
    }
}
