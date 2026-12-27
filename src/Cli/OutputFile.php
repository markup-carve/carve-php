<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The file `--output` names (C2-T-053). It is opened for the first product of the run, so a run that fails before it has
 * one leaves the file as it was. Written in place, it keeps a link, the permissions and a device such as `/dev/stdout`.
 *
 * @internal
 */
final class OutputFile
{
    /**
     * @var resource|null
     */
    private $stream;

    public function __construct(private readonly string $path)
    {
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function write(string $product): void
    {
        if ($this->stream === null) {
            $stream = @fopen($this->path, 'wb');
            $this->stream = $stream === false ? null : $stream;
        }
        if ($this->stream === null || @fwrite($this->stream, $product) !== strlen($product)) {
            throw new InputError($this->path . ': cannot be written', 'output-unwritable');
        }
    }
}
