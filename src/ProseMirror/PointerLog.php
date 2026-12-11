<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * The tree path => editor pointer pairs of one conversion, packed into one string until a lookup needs them: a map of
 * one entry per node costs about twice the bytes while the reader holds the decoded tree.
 *
 * @internal
 */
final class PointerLog
{
    private string $packed = '';

    /**
     * @var array<string, string>|null
     */
    private ?array $map = null;

    public function add(string $path, string $pointer): void
    {
        $this->packed .= pack('NN', strlen($path), strlen($pointer)) . $path . $pointer;
        $this->map = null;
    }

    /**
     * Every pair in the order added; a later pair for the same path replaces the earlier one.
     *
     * @return array<string, string>
     */
    public function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }
        $map = [];
        $offset = 0;
        $length = strlen($this->packed);
        while ($offset < $length) {
            /** @var array{path: int, pointer: int} $sizes */
            $sizes = unpack('Npath/Npointer', $this->packed, $offset);
            $offset += 8;
            $path = substr($this->packed, $offset, $sizes['path']);
            $offset += $sizes['path'];
            $map[$path] = substr($this->packed, $offset, $sizes['pointer']);
            $offset += $sizes['pointer'];
        }

        return $this->map = $map;
    }
}
