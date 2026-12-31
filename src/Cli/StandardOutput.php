<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * Standard output, which may be a full device or a closed pipe: text it does not take whole fails the run as a file does
 * (C2-T-040).
 *
 * @internal
 */
final class StandardOutput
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

    /**
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function write(string $text): void
    {
        if (@fwrite($this->stream, $text) !== strlen($text)) {
            throw new InputError('standard output: cannot be written', 'output-unwritable');
        }
    }

    /**
     * The whole output of a run that has nothing else to do.
     *
     * @param resource $err
     * @param string $text
     *
     * @return int The status of the run.
     */
    public function finish($err, string $text): int
    {
        try {
            $this->write($text);
        } catch (InputError $error) {
            return (new ErrorOutput($err))->failWith($error);
        }

        return 0;
    }
}
