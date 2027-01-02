<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * C2-N-087: the paths of the blocks of a file that is included in the fallback of an extension. The fallback holds them
 * without their extensions, so a block of the file is found there by its place.
 *
 * @internal
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class FallbackPaths
{
    /**
     * The type and the path under the include of the nodes at each place, from the outermost one inward.
     *
     * @var array<string, list<array{string, string}>>
     */
    private array $expanded = [];

    /**
     * @var array<string, string>
     */
    private array $paths = [];

    /**
     * @param array<string, DecodedValue> $include The expanded include node.
     * @param array<string, DecodedValue> $file The tree of the linted source.
     * @param int $shift The bytes of the file in front of the linted source.
     */
    public function __construct(array $include, array $file, private int $shift)
    {
        foreach ($this->children($include) as $path => $child) {
            $this->expand($child, $path);
        }
        $this->match($file, '', null, 0);
        $this->expanded = [];
    }

    /**
     * The path of the block at `$path` of the file, or of the closest one around it that the fallback holds.
     */
    public function under(string $path): string
    {
        for ($end = strlen($path); $end > 0; $end = (int)strrpos($path, '/', $end - strlen($path) - 1)) {
            $under = $this->paths[substr($path, 0, $end)] ?? null;
            if ($under !== null) {
                return $under . preg_replace('~/(?:slots|fallback)(?:/.*)?$~sD', '', substr($path, $end));
            }
        }

        return '';
    }

    /**
     * @param array<string, DecodedValue> $node
     * @param string $path
     */
    private function expand(array $node, string $path): void
    {
        $place = $this->place($node, 0);
        if ($place !== null) {
            $this->expanded[$place][] = [$this->type($node), $path];
        }
        // The places in a nested include count in its own file.
        if ($this->type($node) === 'include') {
            return;
        }
        foreach ($this->children($node) as $step => $child) {
            $this->expand($child, $path . $step);
        }
    }

    /**
     * @param array<string, DecodedValue> $node
     * @param string $path
     * @param string|null $around The place of the parent.
     * @param int $from The first node at that place that the nodes around this one have not taken.
     */
    private function match(array $node, string $path, ?string $around, int $from): void
    {
        $own = $this->place($node, $this->shift);
        $place = $own ?? $around;
        $at = $place === $around ? $from : 0;
        // An extension takes the next node there, whatever it became.
        $type = $this->type($node);
        $any = str_ends_with($type, '_extension');
        $nodes = $this->expanded[$own ?? ''] ?? [];
        foreach ($nodes as $i => [$found, $under]) {
            if ($i >= $at && ($any || $found === $type)) {
                $this->paths[$path] = $under;
                $at = $i + 1;

                break;
            }
        }
        foreach ($this->children($node) as $step => $child) {
            $this->match($child, $path . $step, $place, $at);
        }
    }

    /**
     * @param array<string, DecodedValue> $node
     */
    private function type(array $node): string
    {
        return is_string($node['type'] ?? null) ? $node['type'] : '';
    }

    /**
     * @param array<string, DecodedValue> $node
     * @param int $shift
     */
    private function place(array $node, int $shift): ?string
    {
        $pos = $node['pos'] ?? null;
        if (!is_array($pos) || !is_int($pos['startOffset'] ?? null) || !is_int($pos['endOffset'] ?? null)) {
            return null;
        }

        return "\0" . ($pos['startOffset'] + $shift) . "\0" . ($pos['endOffset'] + $shift);
    }

    /**
     * @param array<string, DecodedValue> $node
     *
     * @return iterable<string, array<string, DecodedValue>> By the step from the node.
     */
    private function children(array $node): iterable
    {
        unset($node['pos'], $node['attrs']);
        foreach (is_array($node['slots'] ?? null) ? $node['slots'] : [] as $name => $slot) {
            $node['slots/' . $name] = $slot;
        }
        foreach ($node as $slot => $value) {
            if (!is_array($value)) {
                continue;
            }
            $single = is_string($value['type'] ?? null);
            foreach ($single ? [$value] : $value as $i => $child) {
                if (is_int($i) && is_array($child) && is_string($child['type'] ?? null)) {
                    /** @var array<string, DecodedValue> $nested */
                    $nested = $child;

                    yield '/' . $slot . ($single ? '' : '/' . $i) => $nested;
                }
            }
        }
    }
}
