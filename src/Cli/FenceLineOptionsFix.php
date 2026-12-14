<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\LineOptions\FenceLineOptionsParser;

/**
 * @internal
 */
final class FenceLineOptionsFix
{
    /**
     * The code-block spans in source order.
     *
     * @var list<array{int, int}>
     */
    private array $codeBlocks = [];

    public function addCodeBlock(int $start, int $end): void
    {
        $this->codeBlocks[] = [$start, $end];
    }

    /**
     * @return array{int, int, string, string}|null
     */
    public function edit(string $source, Diagnostic $entry): ?array
    {
        $range = $entry->range;
        if ($range === null || $entry->file !== null) {
            return null;
        }
        $options = (new FenceLineOptionsParser())->parse(substr($source, $range->startOffset, $range->endOffset - $range->startOffset));
        if ($options === null) {
            return null;
        }
        $lineStart = strrpos(substr($source, 0, $range->startOffset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $head = substr($source, $lineStart, $range->startOffset - $lineStart);
        if (preg_match('/^(.*?)(?:`{3,}|~{3,}) ?[A-Za-z0-9_+.-]+(?: ?"[^"\r\n]*")?(?: ?\[[^\]\r\n]*\])? ?$/', $head, $match) !== 1) {
            return null;
        }
        $prefix = $match[1];
        $priorEnd = $lineStart > 1 && $source[$lineStart - 2] === "\r" ? $lineStart - 2 : $lineStart - 1;
        $priorStart = $lineStart > 0 ? strrpos(substr($source, 0, $priorEnd), "\n") : false;
        $priorStart = $priorStart === false ? 0 : $priorStart + 1;
        $prior = substr($source, $priorStart, max(0, $priorEnd - $priorStart));
        $attrs = new Attrs();
        $continuation = $this->listContinuation($prefix);
        $hasPrior = $this->attached($priorEnd, $lineStart)
            && $this->priorAttributes($prior, $prefix, $attrs);
        $existing = $hasPrior ? $this->existingKeys($attrs) : [];
        $parts = $options->attributeParts($existing);
        $suffixStart = $range->startOffset > 0 && $source[$range->startOffset - 1] === ' '
            ? $range->startOffset - 1 : $range->startOffset;
        $opener = substr($source, $lineStart, $suffixStart - $lineStart);
        if ($parts === []) {
            return [$suffixStart, $range->endOffset, '', $entry->code->value];
        }
        if ($hasPrior) {
            $close = strrpos($prior, '}');
            if ($close === false) {
                return null;
            }
            $prior = substr_replace($prior, ' ' . implode(' ', $parts), $close, 0);
            $break = substr($source, $priorEnd, $lineStart - $priorEnd);

            return [$priorStart, $range->endOffset, $prior . $break . $opener, $entry->code->value];
        }
        $break = $this->lineBreak($source, $range->endOffset);
        $separator = $prefix === '' && trim($prior) !== ''
            ? substr($source, $priorEnd, $lineStart - $priorEnd) : '';
        if ($continuation !== null) {
            $opener = $continuation . substr($opener, strlen($prefix));
        }

        $replacement = $separator . $prefix . '{' . implode(' ', $parts) . '}' . $break . $opener;

        return [$lineStart, $range->endOffset, $replacement, $entry->code->value];
    }

    private function attached(int $priorEnd, int $marker): bool
    {
        $low = 0;
        $high = count($this->codeBlocks);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->codeBlocks[$middle][0] <= $priorEnd) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low > 0 && $this->codeBlocks[$low - 1][1] > $marker;
    }

    private function priorAttributes(string $prior, string $prefix, Attrs $attrs): bool
    {
        $brace = strpos($prior, '{');
        if ($brace === false) {
            return false;
        }
        $priorPrefix = substr($prior, 0, $brace);
        if ($priorPrefix !== $prefix && $this->listContinuation($priorPrefix) !== $prefix) {
            return false;
        }

        return LineShapes::attributeLine($prior, $brace, strlen($prior), $attrs);
    }

    private function lineBreak(string $source, int $from): string
    {
        $lineEnd = strpos($source, "\n", $from);

        return $lineEnd !== false && $lineEnd > 0 && $source[$lineEnd - 1] === "\r" ? "\r\n" : "\n";
    }

    /**
     * @return array<string, true>
     */
    private function existingKeys(Attrs $attrs): array
    {
        $existing = [];
        foreach ($attrs->classes as $class) {
            $existing['class:' . $class] = true;
        }
        foreach ($attrs->pairs as [$key]) {
            $existing[$key] = true;
        }

        return $existing;
    }

    private function listContinuation(string $prefix): ?string
    {
        $at = 0;
        $length = strlen($prefix);
        $out = '';
        $changed = false;
        while ($at < $length) {
            $char = $prefix[$at];
            if ($char === '>' && ($prefix[$at + 1] ?? '') === ' ') {
                $out .= '> ';
                $at += 2;
            } elseif (str_contains('-+*', $char) && preg_match('/^[-+*] \[[ xX]\] /', substr($prefix, $at), $task) === 1) {
                $out .= str_repeat(' ', strlen($task[0]));
                $at += strlen($task[0]);
                $changed = true;
            } elseif (str_contains('-+*', $char) && ($prefix[$at + 1] ?? '') === ' ') {
                $out .= '  ';
                $at += 2;
                $changed = true;
            } elseif (ctype_digit($char) || ctype_alpha($char)) {
                $end = $at;
                while ($end < $length && (ctype_digit($char) ? ctype_digit($prefix[$end]) : ctype_alpha($prefix[$end]))) {
                    $end++;
                }
                if (!str_contains('.)', $prefix[$end] ?? '') || ($prefix[$end + 1] ?? '') !== ' ') {
                    return null;
                }
                $out .= str_repeat(' ', $end + 2 - $at);
                $at = $end + 2;
                $changed = true;
            } elseif ($char === ' ') {
                $out .= ' ';
                $at++;
            } else {
                return null;
            }
        }

        return $changed ? $out : null;
    }
}
