<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * A conservative source reader for plain link definitions and one reference paragraph.
 *
 * @internal
 */
final class SimpleReferences
{
    public function render(string $source, bool $strict = false): ?string
    {
        if (str_starts_with($source, '*[')) {
            return $this->abbreviations($source, $strict);
        }
        if (str_starts_with($source, '[^')) {
            return $this->unreferencedFootnotes($source);
        }
        $lines = explode("\n", rtrim($source, "\n"));
        $destinations = [];
        $i = 0;
        $count = count($lines);
        while ($i < $count && preg_match('~\A\[([a-z0-9]+)\]: ([A-Za-z0-9./-]+)\z~', $lines[$i], $match) === 1) {
            if (isset($destinations[$match[1]])) {
                return null;
            }
            $destinations[$match[1]] = $match[2];
            $i++;
        }
        if ($destinations === []) {
            return null;
        }
        while ($i < $count && $lines[$i] === '') {
            $i++;
        }
        if ($i === $count) {
            return '';
        }
        if ($i !== $count - 1) {
            return null;
        }
        $paragraph = rtrim($lines[$i], ' ');
        if (preg_match('~\A\[[a-z0-9]+\](?: \[[a-z0-9]+\])*\z~', $paragraph) !== 1) {
            return null;
        }
        preg_match_all('~\[([a-z0-9]+)\]~', $paragraph, $matches);
        $anchors = [];
        foreach ($matches[1] as $key) {
            if (!isset($destinations[$key])) {
                return null;
            }
            $anchors[] = '<a href="' . Escape::attr($destinations[$key]) . '">' . $key . '</a>';
        }

        return '<p>' . implode(' ', $anchors) . '</p>';
    }

    private function abbreviations(string $source, bool $strict): ?string
    {
        $lines = explode("\n", rtrim($source, "\n"));
        $definitions = [];
        $i = 0;
        $count = count($lines);
        while ($i < $count && preg_match('~\A\*\[([A-Za-z0-9]+)\]: ([A-Za-z0-9]+(?: [A-Za-z0-9]+)*)\z~', $lines[$i], $match) === 1) {
            if (isset($definitions[$match[1]]) && $strict) {
                return null;
            }
            $definitions[$match[1]] ??= $match[2];
            $i++;
        }
        if ($definitions === []) {
            return null;
        }
        if ($i === $count) {
            return '';
        }
        if ($i !== $count - 1) {
            return null;
        }
        $paragraph = rtrim($lines[$i], ' ');
        if (preg_match('~\A[A-Za-z0-9]+(?: [A-Za-z0-9]+)*\z~', $paragraph) !== 1) {
            return null;
        }
        $html = [];
        foreach (explode(' ', $paragraph) as $word) {
            if (!isset($definitions[$word])) {
                return null;
            }
            $html[] = '<abbr title="' . Escape::attr($definitions[$word]) . '">' . $word . '</abbr>';
        }

        return '<p>' . implode(' ', $html) . '</p>';
    }

    private function unreferencedFootnotes(string $source): ?string
    {
        $lines = explode("\n", rtrim($source, "\n"));
        $labels = [];
        $referenceLine = false;
        foreach ($lines as $line) {
            if (!$referenceLine && preg_match('~\A\[\^([a-z0-9]+)\]: [A-Za-z0-9]+(?: [A-Za-z0-9]+)*\z~', $line, $match) === 1) {
                if (isset($labels[$match[1]])) {
                    return null;
                }
                $labels[$match[1]] = true;

                continue;
            }
            if ($labels === [] || $referenceLine || preg_match('~\A\[\^[a-z0-9]+\](?: \[\^[a-z0-9]+\])* ?\z~', $line) !== 1) {
                return null;
            }
            preg_match_all('~\[\^([a-z0-9]+)\]~', $line, $references);
            foreach ($references[1] as $key) {
                if (!isset($labels[$key])) {
                    return null;
                }
            }
            $referenceLine = true;
        }

        return '';
    }
}
