<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The regular file behind a stream. A terminal is none: it may be the input and the output without a conflict.
 *
 * @internal
 */
final class StreamFile
{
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

    public function identity(): ?string
    {
        $stat = @fstat($this->stream);

        return $stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['ino'] === 0
            ? null
            : $stat['dev'] . ':' . $stat['ino'];
    }
}
