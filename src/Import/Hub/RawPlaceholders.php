<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The raw blocks a hub import sets aside, each behind a placeholder comment (C2-M-065) it swaps back after the import.
 * carve#7764: the comment spells a mark the input does not hold, so no authored comment is taken for a placeholder.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class RawPlaceholders
{
    /**
     * @var string
     */
    private const BASE = 'carve-hub-raw';

    private string $mark;

    /**
     * @var array<int, array{format: string, value: string, title?: string}>
     */
    private array $entries = [];

    public function __construct(string $input)
    {
        $this->mark = self::unusedMark($input, self::BASE);
    }

    /**
     * A mark the input does not contain: `$base` itself, else `$base-x` and the first number of the shortest width
     * that no `$base-x` digit run in the input starts with. One pass; the mark stays short whatever the input spells.
     */
    public static function unusedMark(string $input, string $base): string
    {
        if (!str_contains($input, $base)) {
            return $base;
        }
        $head = $base . '-x';
        $runs = [];
        for ($at = strpos($input, $head); $at !== false; $at = strpos($input, $head, $at + 1)) {
            $start = $at + strlen($head);
            $runs[substr($input, $start, min(strspn($input, '0123456789', $start), 20))] = true;
        }
        // More numbers of this width than distinct runs, so one is free; each run blocks at most one.
        $count = count($runs);
        $width = 1;
        while (9 * 10 ** ($width - 1) <= $count) {
            $width++;
        }
        $blocked = [];
        // A run of digits only is an integer key; strval gives its digits back.
        foreach (array_map(strval(...), array_keys($runs)) as $run) {
            if (strlen($run) >= $width) {
                // A prefix with a leading zero reads as a narrower number, which is never a candidate.
                $blocked[(int)substr($run, 0, $width)] = true;
            }
        }
        $number = 10 ** ($width - 1);
        while (isset($blocked[$number])) {
            $number++;
        }

        return $head . $number;
    }

    /**
     * Sets the content aside and returns the comment that stands for it.
     */
    public function add(string $format, string $value, ?string $title = null): string
    {
        $this->entries[] = ['format' => $format, 'value' => $value] + ($title === null ? [] : ['title' => $title]);

        return '<!--' . $this->mark . '-' . (count($this->entries) - 1) . '-->';
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /**
     * The kept values in order.
     *
     * @return array<int, string>
     */
    public function values(): array
    {
        return array_column($this->entries, 'value');
    }

    /**
     * Replaces text in every kept value.
     */
    public function replaceInValues(string $search, string $replacement): void
    {
        foreach ($this->entries as $index => $entry) {
            $this->entries[$index]['value'] = str_replace($search, $replacement, $entry['value']);
        }
    }

    /**
     * The content behind a comment's text, such as a parsed comment node's data.
     *
     * @return array{format: string, value: string, title?: string}|null
     */
    public function fromCommentData(string $data): ?array
    {
        $prefix = $this->mark . '-';
        if (!str_starts_with($data, $prefix)) {
            return null;
        }
        $digits = substr($data, strlen($prefix));

        return $digits !== '' && ctype_digit($digits) ? $this->entries[(int)$digits] ?? null : null;
    }

    /**
     * The content behind a whole comment, `<!--...-->`, followed by a line feed when `$lineEnd` is set.
     *
     * @return array{format: string, value: string, title?: string}|null
     */
    public function fromComment(string $text, bool $lineEnd): ?array
    {
        if ($lineEnd) {
            if (!str_ends_with($text, "\n")) {
                return null;
            }
            $text = substr($text, 0, -1);
        }
        if (!str_starts_with($text, '<!--') || !str_ends_with($text, '-->')) {
            return null;
        }

        return $this->fromCommentData(substr($text, 4, -3));
    }

    /**
     * The raw block with attributes that a code block with `$value` stands for, or `$node` itself.
     *
     * @param array<DecodedValue> $node
     * @param string $value
     *
     * @return array<DecodedValue>
     */
    public function attributed(array $node, string $value): array
    {
        $kept = $this->fromComment($value, true);
        if ($kept === null) {
            return $node;
        }
        if (isset($kept['title'])) {
            $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
            $keyValues = is_array($attrs['keyValues'] ?? null) ? $attrs['keyValues'] : [];
            $node['attrs'] = ['keyValues' => [...$keyValues, ['title', $kept['title']]]] + $attrs;
        }
        // `data-carve-label` names a code block; a raw block has no label.
        unset($node['groupLabel']);
        $value = str_ends_with($kept['value'], "\n") ? $kept['value'] : $kept['value'] . "\n";

        return ['type' => 'raw_block', 'format' => $kept['format'], 'value' => $value] + $node;
    }
}
