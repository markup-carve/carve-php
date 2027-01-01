<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The frontmatter at the start of a Markdown or GFM file. The importer reads it here, and the Markdown export asks here
 * whether the start of a file without frontmatter would read as one.
 *
 * @internal
 */
final readonly class MarkdownFrontmatter
{
    /**
     * `yaml`, `toml` or `json`, or null where the text starts with no frontmatter.
     */
    public ?string $format;

    public string $value;

    /**
     * The bytes from the start of the text to behind the closing fence line.
     */
    public int $length;

    /**
     * @param string $input The text without its byte-order mark.
     */
    public function __construct(string $input)
    {
        [$this->format, $this->value, $this->length] = $this->typed($input) ?? $this->fenced($input) ?? [null, '', 0];
    }

    /**
     * YAML (`---`) or TOML (`+++`) frontmatter as `micromark-extension-frontmatter` reads it: fenced at the very start.
     *
     * @return array{0: string, 1: string, 2: int}|null
     */
    private function fenced(string $input): ?array
    {
        if (preg_match('/\A(---|\+\+\+)[ \t]*(?:\r\n|\r|\n)/', $input, $open) !== 1) {
            return null;
        }
        $fence = preg_quote($open[1], '/');
        $start = strlen($open[0]);
        if (preg_match('/(?:\A|\r\n|\r|\n)' . $fence . '[ \t]*(?:\r\n|\r|\n|\z)/', $input, $close, PREG_OFFSET_CAPTURE, $start - 1) !== 1) {
            return null;
        }
        $at = (int)$close[0][1];
        $lines = $at < $start ? [] : (preg_split('/\r\n|\r|\n/', substr($input, $start, $at - $start)) ?: []);
        // A bare `---` also starts a CommonMark thematic break. Only a mapping-shaped body makes it metadata (#2799).
        if ($open[1] === '---' && !$this->isMapping($lines)) {
            return null;
        }

        return [$open[1] === '---' ? 'yaml' : 'toml', $this->joined($lines), $at + strlen($close[0][0])];
    }

    /**
     * The three typed openers supported by 0.1 Markdown import, closed by a bare `---`.
     *
     * @return array{0: string, 1: string, 2: int}|null
     */
    private function typed(string $input): ?array
    {
        $typed = '/\A--- ?(yaml|toml|json)[ \t]*(?:\r\n|\r|\n)((?:[^\r\n]*(?:\r\n|\r|\n))*?)---[ \t]*(?:\r\n|\r|\n|\z)/';
        if (preg_match($typed, $input, $match) !== 1) {
            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', $match[2]) ?: [];
        array_pop($lines);

        return [$match[1], $this->joined($lines), strlen($match[0])];
    }

    /**
     * @param array<int, string> $lines
     */
    private function joined(array $lines): string
    {
        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * The #2799 shape test: the first nonblank, noncomment line needs a YAML key at column zero.
     *
     * @param array<int, string> $lines
     */
    private function isMapping(array $lines): bool
    {
        foreach ($lines as $line) {
            if (trim($line) === '' || preg_match('/^[ \t]*#/', $line) === 1) {
                continue;
            }

            return preg_match('/^(?:"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\']|\'\')*+\'|[^\s\-\[\{"\'#:][^:]*):(?:[ \t]|$)/', $line) === 1;
        }

        return false;
    }
}
