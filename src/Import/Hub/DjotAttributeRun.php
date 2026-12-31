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
     * @param bool $failed Whether djot.js gave up on the run at the end of its last line, and not on the line below.
     */
    private function __construct(
        public bool $taken,
        public int $lines,
        private string $source,
        public bool $dedented = false,
        public bool $failed = false,
    ) {
    }

    /**
     * @param array<string> $lines
     * @param int $start
     * @param \Closure(int): int $column The source column of the text of a line.
     * @param (\Closure(int): bool)|null $goesOn Whether the container goes on below the last line, with a blank line.
     */
    public static function at(array $lines, int $start, Closure $column, ?Closure $goesOn = null): self
    {
        $state = 'scan';
        $source = '';
        $count = count($lines);
        for ($at = $start; $at < $count; $at++) {
            $line = ltrim(DjotAttributeLines::untag($lines[$at]), " \t");
            if ($at > $start && (trim($line) === '' || $column($at) <= $column($start))) {
                return new self(false, $at - $start, $source, trim($line) !== '');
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

            // djot.js closes a run that fails before the end of its container's last line as a complete one.
            return $state === 'fail' && !$endsLine && $at === $count - 1 && ($goesOn === null || !$goesOn($at))
                ? new self(true, $at - $start + 1, preg_replace('/\S*+\z/', '}', substr($source, 0, $end - strlen($line))) ?? $source)
                : new self(false, $at - $start + 1, $source, failed: $state === 'fail' && $endsLine);
        }

        return new self(false, $at - $start, $source);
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
