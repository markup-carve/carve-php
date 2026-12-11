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
    public function render(string $source): ?string
    {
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
}
