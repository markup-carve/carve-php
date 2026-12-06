<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

/**
 * The `roundtrip` carrier comments of a flattened container (the opt-in 0.1 Markdown carrier mode): the canonical
 * source of the container without its body, its fence lines widened by the carriers around it, as comments before and
 * after its Markdown.
 *
 * @internal
 */
final class MarkdownCarrierLines
{
    /**
     * The comments before and after the container, or null where its source has no fence pair.
     *
     * @param string $source The canonical source of a document holding only the container, without its body.
     * @param int $depth The number of carried fences around the container.
     *
     * @return array{string, string}|null
     */
    public function markers(string $source, int $depth): ?array
    {
        $lines = explode("\n", rtrim($source));
        $open = -1;
        foreach ($lines as $at => $line) {
            if (preg_match('/^:{3,}(?: |$)/D', $line) === 1) {
                $open = $at;

                break;
            }
        }
        $close = -1;
        $count = count($lines);
        for ($at = $open + 1; $at < $count; $at++) {
            if (preg_match('/^:{3,}$/D', $lines[$at]) === 1) {
                $close = $at;
            }
        }
        if ($open < 0 || $close <= $open) {
            return null;
        }
        $width = str_repeat(':', 3 + $depth);
        $widen = static fn (string $line): string => (string)preg_replace('/^:{3,}/', $width, $line);
        $head = implode('', array_map($this->comment(...), array_slice($lines, 0, $open))) . $this->comment($widen($lines[$open]));
        $after = array_filter(array_slice($lines, $close + 1), static fn (string $line): bool => $line !== '');
        $tail = $this->comment($widen($lines[$close])) . implode('', array_map($this->comment(...), $after));

        return [$head, $tail];
    }

    /**
     * Escapes the only sequence that could close a carrier comment early.
     */
    private function comment(string $line): string
    {
        return '<!-- carve: ' . (string)preg_replace('/--(\\\\*)>/u', '--${1}\\\\>', $line) . " -->\n";
    }
}
