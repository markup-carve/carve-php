<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\ContentNodeInterface;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Span;
use Djot\Node\Inline\Text;
use Djot\Node\Node;

/**
 * @internal
 */
final class DjotWordRun
{
    public function __construct(
        private readonly Node $parent,
        private readonly bool $futureLink,
        private readonly int $boundary,
    ) {
    }

    public function repair(): void
    {
        $parent = $this->parent;
        $futureLink = $this->futureLink;
        $children = $parent->getChildren();
        $last = count($children) - 1;
        if ($last < 0 || !$children[$last] instanceof Span) {
            return;
        }
        $span = $children[$last];
        $wordParts = $this->spanContent($span);
        if ($wordParts === null) {
            return;
        }
        [$word, $wordEscaped] = $wordParts;
        [$run, $escaped, $index] = $this->precedingRun($children, $last);
        if ($run === '') {
            $this->excludeRawMarkerPrefix($parent, $span);

            return;
        }
        if (($children[$index] ?? null) instanceof SoftBreak && str_starts_with($run, '|')) {
            $escaped[0] = true;
        }
        foreach (array_keys($wordEscaped) as $offset) {
            $escaped[strlen($run) + $offset] = true;
        }
        $begin = $this->wordStartWithEscapes($run . $word, $escaped, $this->inLink($parent, $futureLink));
        $taken = strlen($run) - min($begin, strlen($run));
        if ($taken === 0) {
            $this->excludeRawMarkerPrefix($parent, $span);
            $this->excludeEditOpener($parent, $span);

            return;
        }
        $this->moveRunSuffix($parent, $span, $taken);
        $this->excludeRawMarkerPrefix($parent, $span);
        $this->excludeEditOpener($parent, $span);
    }

    /**
     * @return array{string, array<int, true>}|null
     */
    private function spanContent(Span $span): ?array
    {
        $word = '';
        $escaped = [];
        foreach ($span->getChildren() as $part) {
            if (!$part instanceof ContentNodeInterface) {
                return null;
            }
            if ($part instanceof EscapedText) {
                $escaped[strlen($word)] = true;
            }
            $word .= $part->getContent();
        }

        return [$word, $escaped];
    }

    /**
     * @param array<\Djot\Node\Node> $children
     * @param int $last
     *
     * @return array{string, array<int, true>, int}
     */
    private function precedingRun(array $children, int $last): array
    {
        $run = '';
        $escaped = [];
        for ($index = $last - 1; $index >= $this->boundary; $index--) {
            $part = $children[$index];
            if (!$part instanceof Text && !$part instanceof EscapedText) {
                break;
            }
            $content = $part->getContent();
            $shifted = [];
            foreach ($escaped as $offset => $flag) {
                $shifted[$offset + strlen($content)] = $flag;
            }
            $escaped = $shifted;
            if ($part instanceof EscapedText) {
                $escaped[0] = true;
            }
            $run = $content . $run;
        }

        return [$run, $escaped, $index];
    }

    private function inLink(Node $parent, bool $futureLink): bool
    {
        for ($container = $parent; $container !== null; $container = $container->getParent()) {
            if ($container instanceof Link) {
                return true;
            }
        }

        return $futureLink;
    }

    private function excludeRawMarkerPrefix(Node $parent, Span $span): void
    {
        $parts = $span->getChildren();
        $first = $parts[0] ?? null;
        if (!$first instanceof Text) {
            return;
        }
        $children = $parent->getChildren();
        $previous = $children[count($children) - 2] ?? null;
        $second = $parts[1] ?? null;
        if (
            $first->getContent() === '{' && $second instanceof Text
            && preg_match('/^(=[^{}]+\})(.+)$/', $second->getContent(), $match) === 1
        ) {
            $span->removeChildAt(0);
            $second->setContent($match[2]);
            $parent->removeChildAt(count($children) - 1);
            $parent->appendChild(new Text('{' . $match[1]));
            $parent->appendChild($span);

            return;
        }
        if (preg_match('/^(\{=[^{}]+\})(.+)$/', $first->getContent(), $match) === 1) {
            $first->setContent($match[2]);
            $parent->removeChildAt(count($children) - 1);
            $parent->appendChild(new Text($match[1]));
            $parent->appendChild($span);

            return;
        }
        if (
            $previous instanceof Text && str_ends_with($previous->getContent(), '{')
            && preg_match('/^(=[^{}]+\})(.+)$/', $first->getContent(), $match) === 1
        ) {
            $previous->appendContent($match[1]);
            $first->setContent($match[2]);

            return;
        }
        if (count($parts) < 2 || preg_match('/^\{=[^{}]+\}$/', $first->getContent()) !== 1) {
            return;
        }
        $span->removeChildAt(0);
        $parent->removeChildAt(count($parent->getChildren()) - 1);
        $parent->appendChild($first);
        $parent->appendChild($span);
    }

    private function excludeEditOpener(Node $parent, Span $span): void
    {
        $children = $parent->getChildren();
        $last = count($children) - 1;
        $previous = $children[$last - 1] ?? null;
        $first = $span->getChildren()[0] ?? null;
        if (
            !$previous instanceof Text || !str_ends_with($previous->getContent(), '{')
            || !$first instanceof Text || !preg_match('/^[+\-=]\}/', $first->getContent())
        ) {
            return;
        }
        $marker = $first->getContent()[0];
        $first->setContent(substr($first->getContent(), 1));
        $parent->removeChildAt($last);
        $parent->appendChild(new Text($marker));
        $parent->appendChild($span);
    }

    /**
     * @param string $text
     * @param array<int, true> $escaped
     * @param bool $linkText
     */
    private function wordStartWithEscapes(string $text, array $escaped, bool $linkText): int
    {
        $at = strlen($text);
        while ($at > 0) {
            $index = $at - 1;
            $char = $text[$index];
            if ($char === ' ' || ctype_space($char) || $this->unicodeSpaceEndingAt($text, $at)) {
                break;
            }
            if (!isset($escaped[$index]) && ($char === '}' || str_contains("\"'[`>|]", $char))) {
                if ($char === ']' && $linkText) {
                    $at--;

                    continue;
                }
                if ($char !== '}') {
                    break;
                }
                $open = strrpos(substr($text, 0, $index), '{');
                if ($open === false) {
                    if ($index === 0 || !str_contains('+-=~^*_', $text[$index - 1])) {
                        break;
                    }
                } elseif (!isset($escaped[$open]) && !preg_match('/[.#% \tA-Za-z]/', $text[$open + 1] ?? '')) {
                    break;
                }
            }
            if (
                $char === '{' && !isset($escaped[$index])
                && !preg_match('/[.#% \tA-Za-z]/', $text[$index + 1] ?? '')
            ) {
                break;
            }
            $at--;
        }

        return $at;
    }

    private function unicodeSpaceEndingAt(string $text, int $at): bool
    {
        if (ord($text[$at - 1]) < 128) {
            return false;
        }
        $start = $at - 1;
        while ($start > 0 && (ord($text[$start]) & 0xC0) === 0x80) {
            $start--;
        }

        return preg_match('/^\s$/u', substr($text, $start, $at - $start)) === 1;
    }

    private function moveRunSuffix(Node $parent, Span $span, int $taken): void
    {
        $prefix = '';
        while ($taken > 0) {
            $children = $parent->getChildren();
            $index = count($children) - 2;
            $part = $children[$index];
            if (!$part instanceof Text && !$part instanceof EscapedText) {
                break;
            }
            $content = $part->getContent();
            $count = min($taken, strlen($content));
            $prefix = substr($content, -$count) . $prefix;
            $taken -= $count;
            if ($count === strlen($content)) {
                $parent->removeChildAt($index);
            } else {
                $part->setContent(substr($content, 0, -$count));
            }
        }
        $span->prependChild(new Text($prefix));
    }
}
