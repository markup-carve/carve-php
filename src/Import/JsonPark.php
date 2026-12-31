<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use RuntimeException;
use SplTempFileObject;

/**
 * Holds a large tree text outside the heap while the writer runs: the writer's allocations do not fit in the holes
 * the released import arrays leave, so every byte the heap keeps meanwhile adds to the peak (carve-php#5722).
 *
 * @internal
 */
final class JsonPark
{
    /**
     * @var int
     */
    private const MIN_BYTES = 1024 * 1024;

    private string $json = '';

    private ?SplTempFileObject $file = null;

    private int $length;

    /**
     * Takes the text; a text below the threshold, or one the file does not take whole, stays on the heap.
     */
    public function __construct(string &$json)
    {
        $this->length = strlen($json);
        if ($this->length >= self::MIN_BYTES) {
            $file = new SplTempFileObject(0);
            // A temporary folder that is full or missing raises a notice, and the text then stays on the heap.
            if (@$file->fwrite($json) === $this->length) {
                $this->file = $file;
                $json = '';

                return;
            }
        }
        $this->json = $json;
        $json = '';
    }

    /**
     * @throws \RuntimeException The temporary file did not give the text back whole.
     */
    public function take(): string
    {
        if ($this->file === null) {
            return $this->json;
        }
        $this->file->rewind();
        $json = $this->file->fread($this->length);
        $this->file = null;
        if (!is_string($json) || strlen($json) !== $this->length) {
            throw new RuntimeException('The temporary file lost the tree text');
        }

        return $json;
    }
}
