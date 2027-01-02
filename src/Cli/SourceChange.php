<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * What `fmt --check` and `fmt --diff` print for a file that changes (C2-W-100).
 *
 * @internal
 */
final readonly class SourceChange
{
    public function __construct(private string $before, private string $after)
    {
    }

    /**
     * The first line that changes. Lines are compared with their endings and shown without them.
     */
    public function first(string $display): string
    {
        $old = $this->lines($this->before);
        $new = $this->lines($this->after);
        $at = 0;
        while (isset($old[$at]) && $old[$at] === ($new[$at] ?? null)) {
            $at++;
        }

        return $display . ':' . ($at + 1) . "\n" . $this->shown('-', $old[$at] ?? null) . $this->shown('+', $new[$at] ?? null);
    }

    /**
     * A unified diff of one hunk that holds the whole file.
     */
    public function patch(string $display): string
    {
        $old = $this->lines($this->before);
        $new = $this->lines($this->after);

        return "--- a/{$display}\n+++ b/{$display}\n@@ -{$this->range($old)} +{$this->range($new)} @@\n"
            . $this->hunkSide('-', $old) . $this->hunkSide('+', $new);
    }

    /**
     * A missing line is its prefix alone.
     */
    private function shown(string $prefix, ?string $line): string
    {
        return $line === null ? $prefix . "\n" : $prefix . ' ' . preg_replace('/\r?\n$/D', '', $line) . "\n";
    }

    /**
     * @return list<string> Each line with its ending.
     */
    private function lines(string $text): array
    {
        $lines = explode("\n", $text);
        $last = array_pop($lines);
        $lines = array_map(static fn (string $line): string => $line . "\n", $lines);

        return $last === '' ? $lines : [...$lines, $last];
    }

    /**
     * @param list<string> $lines
     */
    private function range(array $lines): string
    {
        return $lines === [] ? '0,0' : '1,' . count($lines);
    }

    /**
     * @param string $mark
     * @param list<string> $lines
     */
    private function hunkSide(string $mark, array $lines): string
    {
        if ($lines === []) {
            return '';
        }
        $text = $mark . implode($mark, $lines);

        return str_ends_with($text, "\n") ? $text : $text . "\n\\ No newline at end of file\n";
    }
}
