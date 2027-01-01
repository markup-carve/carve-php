<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use Exception;

/**
 * The traced writes of one outer write, by their inputs: the C2-W-088 passes and their trials write the same tree with
 * the same escapes again. A write is a function of its arguments and of the `Text` write state, which the key holds;
 * a hit restores the state the write left.
 *
 * @phpstan-import-type WriteState from \MarkupCarve\Carve\Writer\Text
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class PlanSession
{
    public function __construct(private TextWriteContext $text)
    {
    }

    /**
     * @var array<string, int> Entries kept per kind at most.
     */
    private const LIMITS = ['bare' => 64, 'marked' => 16, 'decoded' => 16, 'print' => 512, 'probe' => 2048];

    /**
     * @var array<string, int> The bytes of source each kind keeps at most, weighed by what an entry holds beside its
     *   source: a marked candidate maps every traced character, so a long document keeps few or none.
     */
    private const BYTES = [
        'bare' => 2_000_000,
        'marked' => 4_000_000,
        'decoded' => 2_000_000,
        'print' => 4_000_000,
        'probe' => 4_000_000,
    ];

    /**
     * @var int A longer source is not kept, as `ReadbackRound` keeps no long read-back it is not asked to (carve#6413).
     */
    private const MAX_SOURCE = 65536;

    /**
     * @var int The bytes of a path and its two offsets in the maps of a group write, about.
     */
    private const MAP_ENTRY = 320;

    /**
     * @var array<string, int>
     */
    private const WEIGHTS = ['bare' => 1, 'marked' => 40, 'decoded' => 2, 'print' => 0, 'probe' => 64];

    /**
     * @var array<string, int> The weighed bytes each kind holds.
     */
    private array $held = [];

    /**
     * @var array<string, array<string, array{mixed, WriteState|null, bool}>>|null By kind, oldest first; null outside
     *   `scoped()`.
     */
    private ?array $entries = null;

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function scoped(Closure $write): mixed
    {
        $outer = [$this->entries, $this->held];
        if ($this->entries === null) {
            $this->entries = [];
            $this->held = [];
        }
        try {
            return $write();
        } finally {
            [$this->entries, $this->held] = $outer;
        }
    }

    /**
     * @template T
     *
     * @param string $kind
     * @param array<mixed> $inputs Everything the write reads besides the `Text` state.
     * @param \Closure(): array{T, bool} $write The result and the flag the caller keeps beside it.
     *
     * @return array{T, bool}
     */
    public function remember(string $kind, array $inputs, Closure $write): array
    {
        if ($this->entries === null) {
            return $write();
        }
        $key = self::key([$inputs, $this->text->writeState()], $this->text->nodeKeys);
        $entry = $this->entries[$kind][$key] ?? null;
        if ($entry !== null) {
            unset($this->entries[$kind][$key]);
            $this->entries[$kind][$key] = $entry;
            if ($entry[1] !== null) {
                $this->text->restoreWriteState($entry[1]);
            }

            return [$entry[0], $entry[2]];
        }
        [$result, $flag] = $write();
        $this->keep($kind, $key, [$result, $this->text->writeState(), $flag]);

        return [$result, $flag];
    }

    /**
     * A content probe of the C2-W-088 rounds, by its inputs and the `Text` write state: its result, the characters it
     * charged and the state it left. A run is kept and reused only where it charged no more than the budget left, so it
     * never stopped on the budget of C2-W-133.
     *
     * @template T
     *
     * @param array<mixed> $inputs
     * @param int $budget The characters the probe may still charge.
     * @param \Closure(): array{T, int} $run The result and the characters it charged.
     *
     * @return array{T, int}
     */
    public function probe(array $inputs, int $budget, Closure $run): array
    {
        if ($this->entries === null) {
            return $run();
        }
        $key = self::key([$inputs, $this->text->writeState()], $this->text->nodeKeys);
        $kept = $this->entries['probe'][$key] ?? null;
        if ($kept !== null && is_array($kept[0]) && is_int($kept[0][1] ?? null) && $kept[0][1] <= $budget) {
            if ($kept[1] !== null) {
                $this->text->restoreWriteState($kept[1]);
            }

            return [$kept[0][0], $kept[0][1]];
        }
        $result = $run();
        if ($result[1] <= $budget) {
            $this->keep('probe', $key, [$result, $this->text->writeState(), false]);
        }

        return $result;
    }

    /**
     * A value that depends only on its inputs, as the fingerprint of a parse.
     *
     * @template T
     *
     * @param string $kind
     * @param array<mixed> $inputs
     * @param \Closure(): T $read
     *
     * @return T
     */
    public function read(string $kind, array $inputs, Closure $read): mixed
    {
        if ($this->entries === null) {
            return $read();
        }
        $key = self::key($inputs, $this->text->nodeKeys);
        if (isset($this->entries[$kind][$key])) {
            return $this->entries[$kind][$key][0];
        }
        $value = $read();
        $this->keep($kind, $key, [$value, null, false]);

        return $value;
    }

    /**
     * Adds an entry and drops the oldest while the kind holds more than its count or its bytes.
     *
     * @param string $kind
     * @param string $key
     * @param array{mixed, WriteState|null, bool} $entry
     */
    private function keep(string $kind, string $key, array $entry): void
    {
        [$bytes, $beside] = self::entryBytes($kind, $entry);
        $size = self::WEIGHTS[$kind] * $bytes + $beside;
        if ($bytes > self::MAX_SOURCE || $size > self::BYTES[$kind] || $this->entries === null) {
            return;
        }
        $kept = $this->entries[$kind] ?? [];
        $held = ($this->held[$kind] ?? 0) + $size;
        $kept[$key] = $entry;
        $count = count($kept);
        while ($count-- > self::LIMITS[$kind] || $held > self::BYTES[$kind]) {
            $oldest = array_key_first($kept);
            [$bytes, $beside] = self::entryBytes($kind, $kept[$oldest]);
            $held -= self::WEIGHTS[$kind] * $bytes + $beside;
            unset($kept[$oldest]);
        }
        $this->entries[$kind] = $kept;
        $this->held[$kind] = $held;
    }

    /**
     * The bytes of the source of an entry and of the maps a group write keeps beside it. A probe holds no source but
     * escapes and a write state, weighed by the values they hold.
     *
     * @param string $kind
     * @param array{mixed, WriteState|null, bool} $entry
     *
     * @return array{int, int}
     */
    private static function entryBytes(string $kind, array $entry): array
    {
        if ($kind === 'probe') {
            return [count([$entry[0], $entry[1]], COUNT_RECURSIVE), 0];
        }

        return self::sourceBytes($entry[0]);
    }

    /**
     * @return array{int, int}
     */
    private static function sourceBytes(mixed $value): array
    {
        if (is_string($value)) {
            return [strlen($value), 0];
        }
        $source = is_array($value) ? $value['source'] ?? $value[0] ?? null : null;
        if (!is_array($value) || !is_string($source)) {
            return [0, 0];
        }
        [$starts, $fragments, $glued] = [$value[2] ?? null, $value[3] ?? null, $value[4] ?? null];
        $points = $fragments instanceof CellPairFragments ? $fragments->size() : 0;
        $entries = (is_array($starts) ? count($starts) : 0) + (is_array($glued) ? count($glued) : 0) + $points;

        return [strlen($source), self::MAP_ENTRY * $entries];
    }

    /**
     * The content of the inputs. An object that cannot be serialized, as an extension with a closure, is keyed by its
     * identity; everything beside it keeps its content, since a write frees the trees, layouts and states it probes.
     *
     * @param array<mixed> $inputs
     * @param \MarkupCarve\Carve\Writer\NodeKeys $keys
     */
    public static function key(array $inputs, NodeKeys $keys): string
    {
        $content = $keys->inputs($inputs);
        try {
            return hash('xxh128', serialize($content));
        } catch (Exception) {
            return hash('xxh128', self::parts($content, $keys));
        }
    }

    /**
     * @param array<array-key, DecodedValue> $inputs
     * @param \MarkupCarve\Carve\Writer\NodeKeys $keys
     */
    private static function parts(array $inputs, NodeKeys $keys): string
    {
        $parts = [];
        foreach ($inputs as $at => $input) {
            try {
                $parts[$at] = serialize($input);
            } catch (Exception) {
                $parts[$at] = is_object($input) ? $input::class . '#' . $keys->identity($input) : '[' . self::parts((array)$input, $keys);
            }
        }

        return serialize($parts);
    }
}
