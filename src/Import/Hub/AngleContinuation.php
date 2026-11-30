<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The source line behind an escaped line ending of an angle destination (carve#7054): the 0.1 importer kept the
 * spaces a lazy line holds past the container prefixes it repeats, which the library strips from the paragraph.
 */
final class AngleContinuation
{
    /**
     * @var array<int, string>|null
     */
    private ?array $lines = null;

    /**
     * @var array<int, bool>
     */
    private array $crlf = [];

    /**
     * The quote and list prefixes of a line, by 0-based line, each as kind and width.
     *
     * @var array<int, array<array{string, int}>>
     */
    private array $prefixes = [];

    public function __construct(private string $source)
    {
    }

    /**
     * The spelling of the escaped line ending that ends 1-based `$line`, whose link label sits on `$labelLine`, or
     * null when the source line does not continue with `$text`.
     */
    public function spelling(int $labelLine, int $line, string $text): ?string
    {
        $lines = $this->lines();
        $next = $lines[$line] ?? null;
        if ($next === null) {
            return null;
        }
        $prefixes = $this->prefixesBefore($labelLine - 1);
        $at = 0;
        $consumed = 0;
        foreach ($prefixes as $prefix) {
            $end = self::prefixEnd($next, $at, $prefix);
            if ($end === $at) {
                break;
            }
            $at = $end;
            $consumed++;
        }
        $spaces = strspn($next, " \t", $at);
        if (!str_starts_with(substr($next, $at + $spaces), $text)) {
            return null;
        }
        $kept = $consumed === count($prefixes) ? '' : str_replace([' ', "\t"], ['%20', '%09'], substr($next, $at, $spaces));

        return '%5C' . (($this->crlf[$line - 1] ?? false) ? '%0D' : '') . '%0A' . $kept;
    }

    /**
     * @return array<int, string>
     */
    private function lines(): array
    {
        if ($this->lines !== null) {
            return $this->lines;
        }
        $this->lines = [];
        preg_match_all('/([^\r\n]*)(\r\n|\r|\n|\z)/', $this->source, $matches, PREG_SET_ORDER);
        foreach ($matches as $index => $match) {
            $this->lines[] = $match[1];
            $this->crlf[$index] = $match[2] === "\r\n";
            if ($match[2] === '') {
                break;
            }
        }

        return $this->lines;
    }

    /**
     * The prefixes a 0-based line repeats: its own, or for a lazy line those quotes of the line it continues.
     *
     * @return array<array{string, int}>
     */
    private function prefixesBefore(int $line): array
    {
        $lines = $this->lines();
        $pending = [];
        while (true) {
            if (isset($this->prefixes[$line])) {
                $prefixes = $this->prefixes[$line];

                break;
            }
            $own = self::ownPrefixes($lines[$line] ?? '');
            if ($own !== []) {
                $prefixes = preg_match('/\A[ \t]*(?:>[ \t]*)+\z/', $lines[$line]) === 1 ? [] : $own;
                $this->prefixes[$line] = $prefixes;

                break;
            }
            if ($line === 0 || trim($lines[$line - 1]) === '') {
                $prefixes = [];
                $this->prefixes[$line] = $prefixes;

                break;
            }
            $pending[] = $line;
            $line--;
        }
        foreach (array_reverse($pending) as $lazy) {
            $prefixes = array_values(array_filter($prefixes, static fn (array $prefix): bool => $prefix[0] === 'quote'));
            $this->prefixes[$lazy] = $prefixes;
        }

        return $prefixes;
    }

    /**
     * @return array<array{string, int}>
     */
    private static function ownPrefixes(string $line): array
    {
        $prefixes = [];
        $at = min(strspn($line, ' '), 3);
        $length = strlen($line);
        while ($at < $length) {
            $after = $line[$at + 1] ?? '';
            $horizontal = $after === ' ' || $after === "\t";
            if ($line[$at] === '>') {
                $width = $horizontal ? 2 : 1;
                $prefixes[] = ['quote', $width];
                $at += $width;

                continue;
            }
            if (!str_contains('-*+', $line[$at]) || !$horizontal) {
                break;
            }
            $width = 1 + strspn($line, " \t", $at + 1);
            $prefixes[] = ['list', $width];
            $at += $width;
        }

        return $prefixes;
    }

    /**
     * @param string $line
     * @param int $at
     * @param array{string, int} $prefix
     */
    private static function prefixEnd(string $line, int $at, array $prefix): int
    {
        if ($prefix[0] === 'quote') {
            $marker = $at + strspn($line, " \t", $at);
            if (($line[$marker] ?? '') !== '>') {
                return $at;
            }
            $after = $line[$marker + 1] ?? '';

            return $marker + ($after === ' ' || $after === "\t" ? 2 : 1);
        }
        $width = min(strspn($line, " \t", $at), $prefix[1]);

        return $width < $prefix[1] ? $at : $at + $width;
    }
}
