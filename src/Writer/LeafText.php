<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The text of a leaf without its blanks, with the place of each node in it.
 *
 * @internal
 */
final class LeafText
{
    private string $text = '';

    /**
     * @var array<string, array{int, int}> Where each node starts and ends, by its path.
     */
    private array $places = [];

    public function add(string $value): void
    {
        $this->text .= str_replace([' ', "\t", "\r", "\n"], '', $value);
    }

    public function length(): int
    {
        return strlen($this->text);
    }

    /**
     * Notes the node at `$path`, whose text runs from `$start` to the end.
     */
    public function place(string $path, int $start): void
    {
        $this->places[$path] = [$start, strlen($this->text)];
    }

    /**
     * The last `$before` bytes in front of the node at `$path` and the first `$behind` ones after it.
     */
    public function around(string $path, int $before, int $behind): string
    {
        [$start, $end] = $this->places[$path] ?? [0, 0];
        $from = max(0, $start - $before);

        return substr($this->text, $from, $start - $from) . "\0" . substr($this->text, $end, $behind);
    }
}
