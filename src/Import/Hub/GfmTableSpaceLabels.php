<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * CommonMark reads a footnote label with both a space and a pipe as a link definition. Spell matching table labels
 * with their canonical percent-encoded key before its parser sees them.
 *
 * @internal
 */
final class GfmTableSpaceLabels
{
    /**
     * @var array<string, string>
     */
    private array $keys = [];

    /**
     * @var array<int, string>
     */
    private array $definitions = [];

    /**
     * @var array<string, string>
     */
    private array $outputKeys = [];

    /**
     * @param string $input
     * @param array<int, bool> $ignored Code, raw and indented lines from the source scan.
     */
    public function __construct(string $input, private readonly array $ignored)
    {
        if (preg_match('/\[\^[^\]\n]*[ \t][^\]\n]*\\\|/', $input) !== 1) {
            return;
        }
        $labels = [];
        $previous = '';
        foreach (explode("\n", $input) as $index => $line) {
            if (
                !isset($ignored[$index])
                && preg_match('/^((?: {0,3}>[ \t]?)* {0,3}\[\^)([^\]\n]+)(\]:)/u', $line, $match) === 1
                && preg_match('/^ {0,3}(?:[-+*]|[0-9]+[.)])[ \t]/', $previous) !== 1
            ) {
                $folded = GfmNotes::fold($match[2]);
                $labels[$folded] ??= $match[2];
                if (!str_contains($match[2], '\\|')) {
                    $this->definitions[$index] = $match[2];
                }
            }
            $previous = $line;
        }
        $taken = [];
        foreach ($labels as $label) {
            $taken[GfmNotes::fold($label)] = true;
        }
        foreach ($labels as $folded => $label) {
            if (!str_contains($label, '|') || preg_match('/[ \t]/', $label) !== 1) {
                continue;
            }
            $encoded = strtr(rawurlencode($label), ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*']);
            $key = $encoded;
            for ($suffix = 2; isset($taken[GfmNotes::fold($key)]); $suffix++) {
                $key = $encoded . '-' . $suffix;
            }
            $taken[GfmNotes::fold($key)] = true;
            $this->keys[$folded] = $key;
            if ($key !== $encoded) {
                $escaped = str_replace('|', '\\|', $label);
                $this->outputKeys[$key] = isset($taken[GfmNotes::fold($escaped)]) ? $key : $escaped;
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public function outputKeys(): array
    {
        return $this->outputKeys;
    }

    public function keyFor(string $label): ?string
    {
        return $this->keys[GfmNotes::fold(str_replace('\\|', '|', $label))] ?? null;
    }

    /**
     * @param array<string> $lines
     */
    public function rewriteDefinitions(array &$lines): void
    {
        if ($this->keys === []) {
            return;
        }
        foreach ($lines as $index => &$line) {
            if (!isset($this->definitions[$index])) {
                continue;
            }
            if (preg_match('/^((?: {0,3}>[ \t]?)* {0,3}\[\^)([^\]\n]+)(\]:)/u', $line, $match) !== 1) {
                continue;
            }
            $key = $this->keyFor($match[2]);
            if ($key !== null) {
                $line = substr_replace($line, $key, strlen($match[1]), strlen($match[2]));
            }
        }
        unset($line);
    }
}
