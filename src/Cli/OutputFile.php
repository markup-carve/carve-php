<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The file `--output` names (C2-T-053). It is opened once, after the run has read its inputs: any of them, or a file one
 * includes, may be this file under a name that does not show it. A run without a product leaves it as it was. Written in
 * place, it keeps a link, the permissions and a device such as `/dev/stdout`.
 *
 * @internal
 */
final class OutputFile
{
    /**
     * The products, on disk where they are large.
     *
     * @var resource|null
     */
    private $products;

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
        $own = (new FilePath($path))->target()->identity();
        foreach (array_values($inputs) as $index => $input) {
            $identity = $input === '-' ? (new StreamFile($in))->identity() : (new FilePath($input))->target()->identity();
            if ($identity === $own) {
                $this->withoutProduct[$index] = true;
            }
        }
    }

    /**
     * Names the input that the next products come from.
     */
    public function begin(int $index): void
    {
        $this->current = $index;
    }

    /**
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function write(string $product): void
    {
        $this->products ??= $this->open('php://temp', 'w+b');
        if (@fwrite($this->products, $product) !== strlen($product)) {
            // Incomplete products must not replace a file.
            $this->products = null;

            throw $this->unwritable();
        }
        unset($this->withoutProduct[$this->current]);
    }

    /**
     * Writes the products, unless the run has none for an input that is this file.
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function finish(): void
    {
        if ($this->products === null || $this->withoutProduct !== []) {
            return;
        }
        $size = ftell($this->products);
        rewind($this->products);
        if (@stream_copy_to_stream($this->products, $this->open($this->path, 'wb')) !== $size) {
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
}
