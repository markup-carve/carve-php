<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * Standard output, which may be a full device: text it does not take whole fails the run as a file does (C2-T-040). A
 * reader that closed its pipe, such as `head`, has what it wants, so the run goes on without output.
 *
 * @internal
 */
final class StandardOutput
{
    /**
     * EPIPE, the same number on every system PHP runs on.
     *
     * @var int
     */
    private const BROKEN_PIPE = 32;

    /**
     * @var resource
     */
    private $stream;

    private bool $closed = false;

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
        if ($this->closed) {
            return;
        }
        error_clear_last();
        if (@fwrite($this->stream, $text) !== strlen($text)) {
            $this->closed = str_contains(error_get_last()['message'] ?? '', 'errno=' . self::BROKEN_PIPE . ' ');
            if ($this->closed) {
                return;
            }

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
