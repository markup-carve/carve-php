<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;

/**
 * The read-back groups of each written table source of the call: every write of a document reads its tables again.
 *
 * @internal
 */
final class TableReadbacks
{
    /**
     * @var int
     */
    private const ENTRIES = 256;

    /**
     * @var int
     */
    private const SOURCE_BYTES = 4096;

    /**
     * @var array<string, array{bool, array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: string}>}>
     */
    private array $read = [];

    /**
     * @param string $source
     * @param \Closure(string): array{bool, array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: string}>} $read
     *
     * @return array{bool, array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: string}>} Whether a comment reads
     *   back before the table, and its groups.
     */
    public function of(string $source, Closure $read): array
    {
        if (isset($this->read[$source])) {
            return $this->read[$source];
        }
        $result = $read($source);
        if (strlen($source) <= self::SOURCE_BYTES) {
            if (count($this->read) >= self::ENTRIES) {
                array_shift($this->read);
            }
            $this->read[$source] = $result;
        }

        return $result;
    }
}
