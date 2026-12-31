<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;

/**
 * A block attribute group over one or more lines, read as djot.js reads it: every line after the first is indented.
 *
 * @internal
 */
final readonly class DjotAttributeRun
{
    /**
     * @param bool $taken
     * @param int $lines How many lines a taken run spans, or a refused run read before djot.js gave up on it.
     * @param string $source
     * @param bool $dedented Whether a line without the indentation refused the run.
     * @param int $blanks How many blank lines below its lines djot.js reads with the run.
     */
    private function __construct(
        public bool $taken,
        public int $lines,
        private string $source,
        public bool $dedented = false,
        public int $blanks = 0,
    ) {
    }

    /**
     * @param array<string> $lines
     * @param int $start
     * @param \Closure(int): int $column The source column of the text of a line.
     * @param \Closure(int, bool): array{int, bool} $blanks The blank lines below a line that an open group reads, and
     *     whether the last of them refuses it. The second argument tells whether the group failed before.
     */
    public static function at(array $lines, int $start, Closure $column, Closure $blanks): self
    {
        $state = 'scan';
        $source = '';
        $count = count($lines);
        for ($at = $start; $at < $count; $at++) {
            $line = ltrim(DjotAttributeLines::untag($lines[$at]), " \t");
            if ($at > $start && (trim($line) === '' || $column($at) <= $column($start))) {
                return new self(false, $at - $start, $source, trim($line) !== '', $blanks($at - 1, false)[0]);
            }
            $line = rtrim($line, "\r\n") . "\n";
            $source .= $line;
            [$state, $end] = DjotAttributeOpener::advance($state, $line, $at === $start ? 1 : 0);
            if ($state !== 'done' && $state !== 'fail') {
                continue;
            }
            $endsLine = trim(substr($line, $end + 1)) === '';
            if ($state === 'done' && $endsLine) {
                return new self(true, $at - $start + 1, $source);
            }
            if ($at === $start) {
                return new self(false, 0, $source);
            }

            // djot.js ends a run on the line that closes it or that it fails at the end of, above any blank line.
            [$below, $refused] = $state === 'done' || $endsLine ? [0, true] : $blanks($at, true);

            if (!$refused && $at + $below >= $count - 1) {
                // djot.js closes a run that fails before the end of its container's last line as a complete one.
                $source = preg_replace('/\S*+\z/', '}', substr($source, 0, $end - strlen($line))) ?? $source;

                return new self(true, $at - $start + 1, $source, blanks: $below);
            }

            return new self(false, $at - $start + 1, $source, blanks: $below);
        }

        return new self(false, $at - $start, $source, blanks: $blanks($at - 1, false)[0]);
    }

    /**
     * @param array<string, string> $earlier What the groups before it on the same block set.
     *
     * @return array<string, string>
     */
    public function attributes(array $earlier = []): array
    {
        return DjotAttributeGroup::read($this->source, 0, $earlier)->attributes;
    }
}
