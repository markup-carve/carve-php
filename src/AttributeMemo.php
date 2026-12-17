<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

/**
 * Failure offsets for one scan of one source. A nested bare assignment inside an unquoted value
 * reaches the same delimiter (C2-I-032), then reads the same remaining parts as the outer block.
 *
 * @internal
 */
final class AttributeMemo
{
    /**
     * @var list<int>
     */
    private array $pending = [];

    /**
     * @var array<int, int>
     */
    private array $failed = [];

    private int $limit = -1;

    public function failure(int $start, int $limit): ?int
    {
        return $this->limit === $limit ? $this->failed[$start] ?? null : null;
    }

    /**
     * Only the first equals sign after an opening brace can introduce a nested value.
     * An empty value has its own failure, independent of the following parts.
     */
    public function unquoted(string $value, int $start): void
    {
        $at = 0;
        while (($brace = strpos($value, '{', $at)) !== false) {
            $equals = strpos($value, '=', $brace + 1);
            if ($equals === false || $equals + 1 >= strlen($value)) {
                break;
            }
            $at = $equals + 1;
            $this->pending[] = $start + $at;
        }
    }

    public function finish(int $result, int $limit): void
    {
        if ($result < 0 && $this->pending !== []) {
            if ($limit !== $this->limit) {
                $this->limit = $limit;
                $this->failed = [];
            }
            foreach ($this->pending as $start) {
                $this->failed[$start] = $result;
            }
        }
        $this->pending = [];
    }
}
