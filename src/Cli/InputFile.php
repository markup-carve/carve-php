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

    /**
     * What `fopen()` takes, or `-`.
     */
    public string $path;

    /**
     * What `fopen()` takes, also where the path leads to standard input.
     */
    private string $file;

    public function __construct(private string $given)
    {
        $file = new FilePath($given, 'php://stdin');
        $this->file = $file->path;
        // PHP cannot open a pipe by a name such as `/dev/stdin`, so the open stream is read where it stands.
        $this->path = $file->isStream() || $file->writable() === 'php://fd/0' ? '-' : $file->path;
        $this->display = $this->path === '-' ? '<stdin>' : $given;
    }

    /**
     * @param \MarkupCarve\Carve\Cli\FilePath $output
     * @param resource $in Standard input, which the shell may have redirected from the file.
     */
    public function isFileOf(FilePath $output, $in): bool
    {
        if ($this->path !== '-') {
            return (new FilePath($this->path))->isFileOf($output);
        }
        $file = (new FileStat(@fstat($in)))->identity();

        return $file !== null && $file === $output->file();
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
        if (@is_dir($this->file)) {
            throw new InputError($this->given . ': is a directory');
        }
        $stream = $this->file === '' ? false : @fopen($this->file, 'rb');
        if ($stream === false) {
            throw new InputError($this->given . ': cannot be read');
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
