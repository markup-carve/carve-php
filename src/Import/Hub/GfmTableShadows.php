<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * A definition-shaped continuation of a paragraph can shadow a later table note label in the GFM source scan, while
 * remaining plain text in the parsed document. Keep its temporary key through the HTML read, then spell source back.
 *
 * @internal
 */
final class GfmTableShadows
{
    /**
     * @var array<int, array{raw: string, key: string}>
     */
    private array $lines = [];

    /**
     * @var array<string, string>
     */
    private array $keys = [];

    /**
     * @var array<string, string>
     */
    private array $restore = [];

    /**
     * @var array<string, true>
     */
    private array $used = [];

    public function __construct(string $input)
    {
        $previousParagraph = false;
        $serial = 0;
        $fence = '';
        $fenceSize = 0;
        foreach (explode("\n", $input) as $index => $line) {
            $content = trim($line);
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $fenceMatch)) {
                $run = $fenceMatch[1];
                if ($fence === '') {
                    $fence = $run[0];
                    $fenceSize = strlen($run);
                } elseif ($run[0] === $fence && strlen($run) >= $fenceSize) {
                    $fence = '';
                }
                $previousParagraph = false;

                continue;
            }
            if ($fence !== '') {
                $previousParagraph = false;

                continue;
            }
            if ($previousParagraph && preg_match('/^(?: {0,3}>[ \t]?)* {4,}\[\^([^\]\n]*\|[^\]\n]*)\]:/u', $line, $match)) {
                $folded = GfmNotes::fold($match[1]);
                if (!isset($this->keys[$folded])) {
                    $key = 'carvepipe' . $serial++ . 'x';
                    while (str_contains($input, $key)) {
                        $key .= 'x';
                    }
                    $this->keys[$folded] = $key;
                    $this->restore[$key] = strtr(rawurlencode($match[1]), [
                        '%21' => '!',
                        '%27' => "'",
                        '%28' => '(',
                        '%29' => ')',
                        '%2A' => '*',
                    ]);
                }
                $this->lines[$index] = ['raw' => $match[1], 'key' => $this->keys[$folded]];
            }
            $previousParagraph = $content !== ''
                && preg_match('/^(?:#{1,6}(?:[ \t]|$)|[-+*][ \t]|[0-9]+[.)][ \t]|`{3}|~{3})/', $content) !== 1;
        }
    }

    public function keyFor(string $label): ?string
    {
        $key = $this->keys[GfmNotes::fold(str_replace('\\|', '|', $label))] ?? null;
        if ($key !== null) {
            $this->used[$key] = true;
        }

        return $key;
    }

    /**
     * @param array<string> $lines
     */
    public function replaceDefinitions(array &$lines): void
    {
        foreach ($this->lines as $index => $shadow) {
            if (!isset($this->used[$shadow['key']])) {
                continue;
            }
            $lines[$index] = str_replace('[^' . $shadow['raw'] . ']:', '[^' . $shadow['key'] . ']:', $lines[$index]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function restorations(): array
    {
        return array_intersect_key($this->restore, $this->used);
    }
}
