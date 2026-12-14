<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\LineOptions\FenceLineOptions;

/**
 * @internal
 */
final class FenceLineOptionsFix
{
    /**
     * @return array{int, int, string, string}|null
     */
    public static function edit(string $source, Diagnostic $entry): ?array
    {
        $range = $entry->range;
        if ($range === null || $entry->file !== null) {
            return null;
        }
        $options = FenceLineOptions::parse(substr($source, $range->startOffset, $range->endOffset - $range->startOffset));
        if ($options === null) {
            return null;
        }
        $lineStart = strrpos(substr($source, 0, $range->startOffset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $head = substr($source, $lineStart, $range->startOffset - $lineStart);
        if (preg_match('/^(.*?)(?:`{3,}|~{3,}) ?[A-Za-z0-9_+.-]+ ?$/', $head, $match) !== 1) {
            return null;
        }
        $prefix = $match[1];
        $priorEnd = $lineStart > 1 && $source[$lineStart - 2] === "\r" ? $lineStart - 2 : $lineStart - 1;
        $priorStart = $lineStart > 0 ? strrpos(substr($source, 0, $priorEnd), "\n") : false;
        $priorStart = $priorStart === false ? 0 : $priorStart + 1;
        $prior = substr($source, $priorStart, max(0, $priorEnd - $priorStart));
        $attrs = new Attrs();
        $continuation = self::listContinuation($prefix);
        $hasPrior = $continuation === null && str_starts_with($prior, $prefix)
            && LineShapes::attributeLine($prior, strlen($prefix), strlen($prior), $attrs);
        $existing = $hasPrior ? self::existingKeys($attrs) : [];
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
        $break = str_contains($source, "\r\n") ? "\r\n" : "\n";
        if ($continuation !== null) {
            $opener = $continuation . substr($opener, strlen($prefix));
        }

        return [$lineStart, $range->endOffset, $prefix . '{' . implode(' ', $parts) . '}' . $break . $opener, $entry->code->value];
    }

    /**
     * @return array<string, true>
     */
    private static function existingKeys(Attrs $attrs): array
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

    private static function listContinuation(string $prefix): ?string
    {
        $changed = 0;
        $continuation = preg_replace_callback(
            '/(^|[ >])((?:[-+*]|[0-9]+[.)]) )/',
            /** @param array{0: string, 1: string, 2: string} $match */
            static function (array $match): string {
                return $match[1] . str_repeat(' ', strlen($match[2]));
            },
            $prefix,
            -1,
            $changed,
        );

        return $changed > 0 ? $continuation : null;
    }
}
