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

    private bool $isInput = false;

    private int $current = 0;

    private readonly WriteTarget $target;

    /**
     * @param string $path
     * @param array<\MarkupCarve\Carve\Cli\InputFile> $inputs
     * @param resource $in Standard input.
     * @param \MarkupCarve\Carve\Cli\ErrorOutput $err
     */
    public function __construct(private readonly string $path, array $inputs, $in, private readonly ErrorOutput $err)
    {
        $this->target = new WriteTarget($path);
        $file = new FilePath($path, 'php://stdout');
        foreach (array_values($inputs) as $index => $input) {
            if ($input->isFileOf($file, $in)) {
                $this->withoutProduct[$index] = true;
                $this->isInput = true;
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
        $this->products ??= @fopen('php://temp', 'w+b') ?: throw $this->unwritable();
        if (@fwrite($this->products, $product) !== strlen($product)) {
            // Incomplete products must not replace a file.
            $this->products = null;

            throw $this->unwritable();
        }
        unset($this->withoutProduct[$this->current]);
    }

    /**
     * This output where an include of the command may have read the file it replaces. An input may be replaced also where
     * it is included, and an open stream is no file here, wherever the shell sends it (C2-T-015).
     */
    public function overAnInclude(string $command): ?self
    {
        $file = new FilePath($this->path, 'php://stdout');
        $isOpen = $file->isStream() || str_starts_with($file->writable(), 'php://fd/');

        return $command === 'fmt' || $this->isInput || $isOpen || $file->file() === null ? null : $this;
    }

    /**
     * Drops every product where this output is one of the files.
     *
     * @param array<string> $included The files that the includes of an input read.
     *
     * @throws \MarkupCarve\Carve\Cli\UsageError
     */
    public function refuse(array $included): void
    {
        $file = new FilePath($this->path);
        foreach (array_unique($included) as $path) {
            if ($file->isFileOf(new FilePath($path))) {
                $this->products = null;

                throw new UsageError('--output names an included file: ' . $this->path);
            }
        }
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
        if ($this->copy($this->products) !== $size) {
            throw $this->unwritable();
        }
    }

    /**
     * @param resource $products
     *
     * @return int|false The count of the bytes read and passed on.
     */
    private function copy($products): int|false
    {
        if (!$this->target->isStandardError()) {
            $stream = $this->target->open();

            return $stream === false ? false : @stream_copy_to_stream($products, $stream);
        }
        $size = 0;
        while (is_string($text = @fread($products, 65536)) && $text !== '') {
            $this->err->product($text);
            $size += strlen($text);
        }

        return $size;
    }

    private function unwritable(): InputError
    {
        return new InputError($this->path . ': cannot be written', 'output-unwritable');
    }
}
