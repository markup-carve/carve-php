<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The file `--output` names (C2-T-053). It is opened for the first product of the run, so a run that fails before it has
 * one leaves the file as it was. Written in place, it keeps a link, the permissions and a device such as `/dev/stdout`.
 * Where it is an input too, the products wait for `finish()`, as the run still has to read it.
 *
 * @internal
 */
final class OutputFile
{
    /**
     * @var resource|null
     */
    private $stream;

    private readonly bool $isInput;

    private ?string $held = null;

    /**
     * @param string $path
     * @param array<string> $inputs
     */
    public function __construct(private readonly string $path, array $inputs)
    {
        $this->isInput = $this->isOneOf($inputs);
    }

    public function write(string $product): void
    {
        if ($this->isInput) {
            $this->held .= $product;
        } else {
            $this->put($product);
        }
    }

    /**
     * Writes the held products, unless the file is one of the inputs that a stopped run did not convert.
     *
     * @param array<string> $unread
     */
    public function finish(array $unread): void
    {
        if ($this->held !== null && !$this->isOneOf($unread)) {
            $this->put($this->held);
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    private function put(string $product): void
    {
        if ($this->stream === null) {
            $stream = @fopen($this->path, 'wb');
            $this->stream = $stream === false ? null : $stream;
        }
        if ($this->stream === null || @fwrite($this->stream, $product) !== strlen($product)) {
            throw new InputError($this->path . ': cannot be written', 'output-unwritable');
        }
    }

    /**
     * @param array<string> $files
     */
    private function isOneOf(array $files): bool
    {
        $own = $this->identity($this->path);

        return $own !== null && in_array($own, array_map($this->identity(...), array_diff($files, ['-'])), true);
    }

    /**
     * The file past its links. Windows has no inode for every file system.
     */
    private function identity(string $path): ?string
    {
        $stat = @stat($path);
        if ($stat === false) {
            return null;
        }

        return $stat['ino'] === 0 ? (string)realpath($path) : $stat['dev'] . ':' . $stat['ino'];
    }
}
