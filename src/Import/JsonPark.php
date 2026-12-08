<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use RuntimeException;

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

    /**
     * @param string|null $json The text, where the heap keeps it.
     * @param resource|null $stream The temporary stream that holds it otherwise.
     * @param int $length The length of the text.
     */
    private function __construct(private ?string $json, private mixed $stream, private int $length)
    {
    }

    /**
     * Takes the text; a text below the threshold, or one the stream does not take whole, stays on the heap.
     */
    public static function park(string &$json): self
    {
        if (strlen($json) < self::MIN_BYTES) {
            $parked = new self($json, null, strlen($json));
            $json = '';

            return $parked;
        }
        $stream = fopen('php://temp/maxmemory:0', 'w+b');
        if ($stream === false || fwrite($stream, $json) !== strlen($json)) {
            $parked = new self($json, null, strlen($json));
        } else {
            $parked = new self(null, $stream, strlen($json));
        }
        $json = '';

        return $parked;
    }

    /**
     * @throws \RuntimeException The temporary stream did not give the text back whole.
     */
    public function take(): string
    {
        if ($this->json !== null || !is_resource($this->stream)) {
            return (string)$this->json;
        }
        rewind($this->stream);
        $json = stream_get_contents($this->stream);
        fclose($this->stream);
        $this->stream = null;
        if (!is_string($json) || strlen($json) !== $this->length) {
            throw new RuntimeException('The temporary stream lost the tree text');
        }

        return $json;
    }
}
