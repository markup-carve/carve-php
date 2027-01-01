<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * One write of `Writer\Check\TreeGroupWriter`, as carve-js writes a group: the inline writer leaves the escapes it
 * cannot decide alone to the rounds, and reports the emphasis and strong nodes it braced for their neighbors (carve-js
 * `gluedPart` and `markForm`), by path. The `Writer` memo keys on whether one runs.
 *
 * @internal
 */
final class GroupWrite
{
    /**
     * @var array<string, true>|null
     */
    private ?array $paths = null;

    /**
     * @var array<string, true>|null The glue of a spell write, which carve-js decides in every write of inlines.
     */
    private ?array $spelled = null;

    /**
     * Whether the write since `start()` reached a place where a write outside a group spells otherwise.
     */
    private bool $diverged = false;

    public function active(): bool
    {
        return $this->paths !== null;
    }

    public function start(): void
    {
        $this->paths = [];
        $this->diverged = false;
    }

    /**
     * Notes that the write took the group write's own branch at a place where a write outside a group can differ.
     */
    public function diverge(): void
    {
        $this->diverged = true;
    }

    /**
     * Whether the last group write took no branch of its own, so a write outside a group spells the same.
     */
    public function diverged(): bool
    {
        return $this->diverged;
    }

    /**
     * The paths noted so far.
     *
     * @return array<string, true>
     */
    public function noted(): array
    {
        return $this->paths ?? [];
    }

    /**
     * Starts writing a group again, and gives what `resume()` takes to leave no trace of that write.
     *
     * @return array{array<string, true>|null, bool}
     */
    public function suspend(): array
    {
        $outer = [$this->paths, $this->diverged];
        $this->start();

        return $outer;
    }

    /**
     * @param array{array<string, true>|null, bool} $outer
     */
    public function resume(array $outer): void
    {
        [$this->paths, $this->diverged] = $outer;
    }

    public function note(string $path): void
    {
        if ($this->paths !== null) {
            $this->paths[$path] = true;
        }
        if ($this->spelled !== null) {
            $this->spelled[$path] = true;
        }
    }

    /**
     * Starts collecting the glue of a spell write, which leaves the group write behavior off.
     *
     * @return array<string, true>|null The collection of an enclosing spell write, for `takeSpelled`.
     */
    public function startSpelled(): ?array
    {
        $outer = $this->spelled;
        $this->spelled = [];

        return $outer;
    }

    /**
     * @param array<string, true>|null $outer
     *
     * @return array<string, true>
     */
    public function takeSpelled(?array $outer): array
    {
        $paths = $this->spelled ?? [];
        $this->spelled = $outer;

        return $paths;
    }

    /**
     * Ends the collection.
     *
     * @return array<string, true>
     */
    public function take(): array
    {
        $paths = $this->paths ?? [];
        $this->paths = null;

        return $paths;
    }
}
