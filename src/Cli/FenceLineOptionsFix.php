<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\LineOptions\FenceLineOptionsParser;
use MarkupCarve\Carve\Utf8;

/**
 * @internal
 */
final class FenceLineOptionsFix
{
    /**
     * A list marker, or the marker of a footnote or a description.
     *
     * @var string
     */
    private const MARKER = '~\G(?:[-+*.]|[0-9]+[.)]|[A-Za-z]+[.)]|:|\[\^(?:\\\\.|[^\]\\\\])*+\]:)~';

    /**
     * What follows a marker and its attributes: its spaces and the box of a task (C2-B-046).
     *
     * @var string
     */
    private const TASK = '~\G +(?:\[[ xX_/!\->?]\] )?~';

    /**
     * The code-block spans in source order.
     *
     * @var list<array{int, int, array<string, true>}>
     */
    private array $codeBlocks = [];

    public function addCodeBlock(int $start, int $end, ?Attributes $attrs): void
    {
        $this->codeBlocks[] = [$start, $end, $attrs === null ? [] : $this->existingKeys($attrs)];
    }

    /**
     * @return array{int, int, string, string, \MarkupCarve\Carve\Cli\FenceMove}|null
     */
    public function edit(string $source, Diagnostic $entry): ?array
    {
        $range = $entry->range;
        if ($range === null || $entry->file !== null) {
            return null;
        }
        $options = (new FenceLineOptionsParser())->parse(substr($source, $range->startOffset, $range->endOffset - $range->startOffset));
        $block = $options === null ? null : $this->containing($range->startOffset);
        if ($options === null || $block === null) {
            return null;
        }
        $lineStart = $this->lineStart($source, $range->startOffset);
        $head = substr($source, $lineStart, $range->startOffset - $lineStart);
        if (preg_match('/^(.*?)(?:`{3,}|~{3,}) ?[A-Za-z0-9_+.-]+(?: ?"[^"\r\n]*")?(?: ?\[[^\]\r\n]*\])?[ \t]*$/D', $head, $match) !== 1) {
            return null;
        }
        $parts = $options->attributeParts($block[2]);
        $opener = rtrim($head, " \t");
        if ($parts === []) {
            return [$lineStart + strlen($opener), $range->endOffset, '', $entry->code->value, new FenceMove($block[0], [])];
        }
        if ($block[0] < $lineStart && $lineStart > $this->textStart($source)) {
            $close = $this->attributeClose($source, $block[0], $lineStart);
            if ($close === null) {
                return null;
            }
            $text = ' ' . implode(' ', $parts) . substr($source, $close, $lineStart + strlen($opener) - $close);

            return [$close, $range->endOffset, $text, $entry->code->value, new FenceMove($block[0], $parts)];
        }
        $texts = $this->insertions($source, $lineStart, $match[1], '{' . implode(' ', $parts) . '}', substr($opener, strlen($match[1])));
        if ($texts === null) {
            return null;
        }

        return [$lineStart, $range->endOffset, $texts[0], $entry->code->value, new FenceMove($block[0], $parts, $texts[1])];
    }

    /**
     * The opener below its attribute line, and the same with a blank line above, or the other way round.
     *
     * @return array{string, string|null}|null
     */
    private function insertions(string $source, int $lineStart, string $prefix, string $attributes, string $opener): ?array
    {
        $continuation = $this->continuation($prefix);
        if ($continuation === null) {
            return null;
        }
        $break = $this->lineBreak($source, $lineStart);
        $direct = $prefix . $attributes . $break . $continuation . $opener;
        $prior = (string)preg_replace('/\r$/D', '', substr($source, 0, max(0, $lineStart - 1)));
        $prior = substr($prior, $this->lineStart($source, strlen($prior)));
        if ($continuation !== $prefix || trim($prior, " \t") === '') {
            return [$direct, null];
        }
        $apart = rtrim($prefix, " \t") . $break . $direct;

        return $prefix === '' ? [$apart, $direct] : [$direct, $apart];
    }

    /**
     * The offset behind a byte order mark, which is no part of the first line.
     */
    private function textStart(string $source): int
    {
        return str_starts_with($source, "\u{feff}") ? 3 : 0;
    }

    private function lineStart(string $source, int $at): int
    {
        $feed = strrpos(substr($source, 0, $at), "\n");

        return $feed === false ? min($at, $this->textStart($source)) : $feed + 1;
    }

    private function attributeClose(string $source, int $start, int $end): ?int
    {
        $close = null;
        foreach (explode("\n", substr($source, $start, $end - $start)) as $line) {
            $brace = strpos($line, '{');
            $last = strrpos($line, '}');
            if ($brace !== false && $last !== false && !str_contains(substr($line, 0, $brace), '%%')) {
                $close = $start + $last;
            }
            $start += strlen($line) + 1;
        }

        return $close;
    }

    /**
     * @return array{int, int, array<string, true>}|null
     */
    private function containing(int $marker): ?array
    {
        $low = 0;
        $high = count($this->codeBlocks);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->codeBlocks[$middle][0] <= $marker) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low > 0 && $this->codeBlocks[$low - 1][1] > $marker ? $this->codeBlocks[$low - 1] : null;
    }

    private function lineBreak(string $source, int $from): string
    {
        $lineEnd = strpos($source, "\n", $from);

        return $lineEnd !== false && $lineEnd > 0 && $source[$lineEnd - 1] === "\r" ? "\r\n" : "\n";
    }

    /**
     * @return array<string, true>
     */
    private function existingKeys(Attributes $attrs): array
    {
        $existing = [];
        foreach ($attrs->classes ?? [] as $class) {
            $existing['class:' . $class] = true;
        }
        foreach ($attrs->keyValues ?? [] as [$key]) {
            $existing[strtolower($key)] = true;
        }

        return $existing;
    }

    /**
     * The prefix of the next line in the containers that `$prefix` opens or continues, or null where it holds other text.
     */
    private function continuation(string $prefix): ?string
    {
        $out = '';
        $length = strlen($prefix);
        for ($at = 0; $at < $length;) {
            if (strpbrk($prefix[$at], " \t>") !== false) {
                $out .= $prefix[$at++];

                continue;
            }
            $end = $this->markerEnd($prefix, $at);
            if ($end < 0) {
                return null;
            }
            $out .= str_repeat(' ', Utf8::columnBehind($prefix, 0, $end, 0) - Utf8::columnBehind($prefix, 0, $at, 0));
            $at = $end;
        }

        return $out;
    }

    /**
     * The end of the marker at `$at` with its attributes (C2-B-101), its spaces and its task box, or -1.
     */
    private function markerEnd(string $prefix, int $at): int
    {
        if (preg_match(self::MARKER, $prefix, $marker, 0, $at) !== 1) {
            return -1;
        }
        $end = $at + strlen($marker[0]);
        while (($prefix[$end] ?? '') === '{') {
            $after = AttributeParser::read($prefix, $end, strlen($prefix), new Attrs());
            if ($after <= $end) {
                return -1;
            }
            $end = $after;
        }

        return preg_match(self::TASK, $prefix, $task, 0, $end) === 1 ? $end + strlen($task[0]) : -1;
    }
}
