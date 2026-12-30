<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * An input of the command line: a path, or `-` for standard input (C2-T-011).
 *
 * @internal
 */
final readonly class InputFile
{
    /**
     * The name in messages.
     */
    public string $display;

    public function __construct(private string $path)
    {
        $this->display = $path === '-' ? '<stdin>' : $path;
    }

    /**
     * @param resource $in Standard input.
     */
    public function read($in): string
    {
        return $this->path === '-' ? $this->bytes($in) : $this->readPath();
    }

    /**
     * The bytes of the path, also where it is `-`.
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function readPath(): string
    {
        // PHP opens a directory on Linux and reads it as an empty file.
        if (@is_dir($this->path)) {
            throw new InputError($this->path . ': is a directory');
        }
        $stream = $this->path === '' ? false : @fopen($this->path, 'rb');
        if ($stream === false) {
            throw new InputError($this->path . ': cannot be read');
        }

        return $this->bytes($stream);
    }

    /**
     * @param resource $stream
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    private function bytes($stream): string
    {
        $bytes = StdinReader::read($stream);

        return $bytes === false ? throw new InputError($this->display . ': cannot be read') : $bytes;
    }
}
