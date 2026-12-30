<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The file `--output` names (C2-T-053). It is opened for the first product of the run, so a run that fails before it has
 * one leaves the file as it was. Written in place, it keeps a link, the permissions and a device such as `/dev/stdout`.
 * Where it is an input too, the products wait in a temporary file, as the run still has to read it.
 *
 * @internal
 */
final class OutputFile
{
    /**
     * @var resource|null
     */
    private $stream;

    /**
     * @var resource|null
     */
    private $held;

    /**
     * The inputs that are this file and have no product yet, by index.
     *
     * @var array<int, true>
     */
    private array $withoutProduct = [];

    private int $current = 0;

    /**
     * @param string $path
     * @param array<string> $inputs
     * @param resource $in Standard input, which the shell may have redirected from the file.
     */
    public function __construct(private readonly string $path, array $inputs, $in)
    {
        $own = $this->identity($path);
        foreach (array_values($inputs) as $index => $input) {
            if (($input === '-' ? $this->streamIdentity($in) : $this->identity($input)) === $own) {
                $this->withoutProduct[$index] = true;
            }
        }
        if ($this->withoutProduct !== []) {
            $this->held = $this->open('php://temp', 'w+b');
        }
    }

    /**
     * Names the input that the next products come from.
     */
    public function begin(int $index): void
    {
        $this->current = $index;
    }

    public function write(string $product): void
    {
        $this->stream ??= $this->held ?? $this->open($this->path, 'wb');
        if (@fwrite($this->stream, $product) !== strlen($product)) {
            // An incomplete copy must not replace the input.
            $this->held = null;

            throw $this->unwritable();
        }
        unset($this->withoutProduct[$this->current]);
    }

    /**
     * Writes the held products, unless the run has none for an input that is this file.
     */
    public function finish(): void
    {
        if ($this->held === null || $this->stream === null || $this->withoutProduct !== []) {
            return;
        }
        $size = ftell($this->held);
        rewind($this->held);
        if (@stream_copy_to_stream($this->held, $this->open($this->path, 'wb')) !== $size) {
            throw $this->unwritable();
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\InputError
     *
     * @return resource
     */
    private function open(string $path, string $mode)
    {
        $stream = $path === '' ? false : @fopen($path, $mode);

        return $stream === false ? throw $this->unwritable() : $stream;
    }

    private function unwritable(): InputError
    {
        return new InputError($this->path . ': cannot be written', 'output-unwritable');
    }

    /**
     * The file past its links, or the place of one that does not exist. Windows has no inode for every file system.
     */
    private function identity(string $path): string
    {
        $stat = @stat($path);
        if ($stat === false) {
            // A descriptor has no stat by name. Opening it copies it, where any other stream could block or lose input.
            $stream = preg_match('~^php://(stdin|fd/\d+)$~iD', $path) === 1 ? @fopen($path, 'rb') : false;
            $behind = $stream === false ? null : $this->streamIdentity($stream);
            if ($behind !== null) {
                return $behind;
            }

            return (@realpath(dirname($path)) ?: dirname($path)) . '/' . basename($path);
        }

        return $stat['ino'] === 0 ? (string)realpath($path) : $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * The regular file behind a stream. A terminal is none: it may be the input and the output without a conflict.
     *
     * @param resource $stream
     */
    private function streamIdentity($stream): ?string
    {
        $stat = @fstat($stream);

        return $stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['ino'] === 0
            ? null
            : $stat['dev'] . ':' . $stat['ino'];
    }
}
