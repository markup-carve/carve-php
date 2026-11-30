<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\NodeIterator;
use League\CommonMark\Reference\ReferenceInterface;
use League\CommonMark\Util\RegexHelper;
use League\CommonMark\Util\UrlEncoder;

/**
 * CommonMark encodes destinations before rendering HTML. Recover them from the corresponding GFM destination token,
 * rather than from arbitrary matching text elsewhere in the document.
 */
final class AuthoredDestinations
{
    private int $nextOffset = 0;

    private int|false|null $nextBracket = null;

    private int|false|null $nextAngle = null;

    /**
     * @var array<int, string>
     */
    private array $referenceDestinations = [];

    /**
     * @var array<string, array<array{string, int}>>|null
     */
    private ?array $definitions = null;

    /**
     * @var array<array{int, int}>|null
     */
    private ?array $ignored = null;

    private bool $hasCode;

    private bool $hasReferences;

    public function __construct(private string $source)
    {
        $this->hasCode = str_contains($source, '`') || str_contains($source, '<')
            || str_contains($source, "\t") || str_contains($source, '    ') || str_contains($source, '~~~');
        $this->hasReferences = str_contains($source, ']:');
    }

    public function restore(DocumentParsedEvent $event): void
    {
        if (!self::hasEncodedUrl($event->getDocument())) {
            return;
        }
        if ($this->hasCode) {
            $this->ignored = $this->ignoredRanges($event);
        }
        $this->restoreNode($event->getDocument());
    }

    private static function hasEncodedUrl(Node $document): bool
    {
        foreach ($document->iterator() as $node) {
            if ($node instanceof AbstractWebResource && !$node instanceof BareUrlLink && str_contains($node->getUrl(), '%')) {
                return true;
            }
        }

        return false;
    }

    private function restoreNode(Node $node): void
    {
        foreach ($node->children() as $child) {
            $this->restoreNode($child);
        }
        if (!$node instanceof AbstractWebResource || $node instanceof BareUrlLink) {
            return;
        }
        $url = $node->getUrl();
        if (!str_contains($url, '%')) {
            return;
        }
        $reference = $this->hasReferences && $node->data->has('reference') ? $node->data->get('reference') : null;
        $authored = $reference instanceof ReferenceInterface
            ? $this->fromReference($reference, $url)
            : $this->fromInline($url);
        if ($authored !== null) {
            // A raw space or tab would end the native destination.
            $node->setUrl(str_replace([' ', "\t"], ['%20', '%09'], $authored));
        }
    }

    private function fromReference(ReferenceInterface $reference, string $url): ?string
    {
        $id = spl_object_id($reference);
        if (isset($this->referenceDestinations[$id])) {
            return $this->referenceDestinations[$id];
        }
        $label = mb_strtolower(trim($reference->getLabel()));
        foreach ($this->definitions()[$label] ?? [] as [$line, $at]) {
            if ($this->hasCode && $this->inCode($at)) {
                continue;
            }
            $start = strpos($line, ']:');
            $lineEnd = strpos($line, "\n");
            if ($start !== false && $lineEnd !== false && trim(substr($line, $start + 2, $lineEnd - $start - 2)) === '') {
                $start = $lineEnd - 1;
            }
            $authored = $start === false ? null : self::readDestination($line, $start + 2);
            if ($authored !== null && self::matches($authored, $url)) {
                $this->referenceDestinations[$id] = RegexHelper::unescape($authored);

                return $this->referenceDestinations[$id];
            }
        }

        return null;
    }

    /**
     * @return array<string, array<array{string, int}>>
     */
    private function definitions(): array
    {
        if ($this->definitions !== null) {
            return $this->definitions;
        }
        $this->definitions = [];
        preg_match_all(
            '/^ {0,3}(?:> ?)* {0,3}\[([^\r\n]+?)\]:[^\r\n]*(?:\r?\n[ \t]+[^\r\n]+)?/m',
            $this->source,
            $matches,
            PREG_OFFSET_CAPTURE,
        );
        foreach ($matches[0] as $i => [$line, $at]) {
            $label = mb_strtolower(trim($matches[1][$i][0]));
            $this->definitions[$label][] = [$line, $at];
        }

        return $this->definitions;
    }

    private function fromInline(string $url): ?string
    {
        $scan = $this->nextOffset;
        $length = strlen($this->source);
        while ($scan < $length) {
            if ($this->nextBracket === null || ($this->nextBracket !== false && $this->nextBracket < $scan)) {
                $this->nextBracket = strpos($this->source, '](', $scan);
            }
            if ($this->nextAngle === null || ($this->nextAngle !== false && $this->nextAngle < $scan)) {
                $this->nextAngle = strpos($this->source, '<', $scan);
            }
            $bracket = $this->nextBracket;
            $angle = $this->nextAngle;
            if ($bracket === false && $angle === false) {
                break;
            }
            $isBracket = $bracket !== false && ($angle === false || $bracket < $angle);
            $at = $isBracket ? $bracket : $angle;
            if ($at === false) {
                break;
            }
            if (($isBracket && !$this->isLinkClose($at)) || ($this->hasCode && $this->inCode($at))) {
                $scan = $at + ($isBracket ? 2 : 1);

                continue;
            }
            $authored = $isBracket
                ? self::readDestination($this->source, $at + 2)
                : self::readAngle($this->source, $at);
            if ($authored !== null && self::matches($authored, $url, !$isBracket)) {
                $this->nextOffset = $at + 1;

                return $isBracket ? RegexHelper::unescape($authored) : $authored;
            }
            $scan = $at + ($isBracket ? 2 : 1);
        }

        return null;
    }

    private function isLinkClose(int $at): bool
    {
        if ($this->escapedAt($at)) {
            return false;
        }
        if ($at >= 2 && $this->source[$at - 2] === '[' && !$this->escapedAt($at - 2)) {
            return true;
        }
        $depth = 1;
        for ($i = $at - 1; $i >= max(0, $at - 1001); $i--) {
            $char = $this->source[$i];
            if ($char === "\n") {
                break;
            }
            if ($char === ']' && !$this->escapedAt($i)) {
                $depth++;
            } elseif ($char === '[' && !$this->escapedAt($i)) {
                $depth--;
                if ($depth === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function escapedAt(int $at): bool
    {
        $slashes = 0;
        while ($at > 0 && $this->source[$at - 1] === '\\') {
            $slashes++;
            $at--;
        }

        return $slashes % 2 === 1;
    }

    private static function matches(string $authored, string $url, bool $autolink = false): bool
    {
        if ($authored === $url || rawurldecode($url) === $authored) {
            return true;
        }

        return UrlEncoder::unescapeAndEncode($autolink ? $authored : RegexHelper::unescape($authored)) === $url;
    }

    private static function readAngle(string $source, int $at): ?string
    {
        $end = strpos($source, '>', $at + 1);
        if ($end === false || str_contains(substr($source, $at + 1, $end - $at - 1), '<')) {
            return null;
        }

        return substr($source, $at + 1, $end - $at - 1);
    }

    private static function readDestination(string $source, int $at): ?string
    {
        $length = strlen($source);
        while ($at < $length && ($source[$at] === ' ' || $source[$at] === "\t")) {
            $at++;
        }
        if (($source[$at] ?? null) === '<') {
            return self::readAngle($source, $at);
        }
        $start = $at;
        $simple = strcspn($source, " \t\r\n)\\(", $at);
        if (!in_array($source[$at + $simple] ?? '', ['\\', '('], true)) {
            return $simple > 0 ? substr($source, $at, $simple) : null;
        }
        $parens = 0;
        while ($at < $length) {
            $char = $source[$at];
            if ($char === '\\' && isset($source[$at + 1])) {
                $at += 2;

                continue;
            }
            if ($char === '(') {
                $parens++;
            } elseif ($char === ')') {
                if ($parens === 0) {
                    break;
                }
                $parens--;
            } elseif ($char === "\n" || $char === "\r" || $char === "\t" || $char === ' ') {
                break;
            }
            $at++;
        }

        return $at > $start ? substr($source, $start, $at - $start) : null;
    }

    private function inCode(int $at): bool
    {
        if (!$this->hasCode) {
            return false;
        }
        $ranges = $this->ignored ?? [];
        $low = 0;
        $high = count($ranges) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            [$start, $end] = $ranges[$middle];
            if ($at < $start) {
                $high = $middle - 1;
            } elseif ($at >= $end) {
                $low = $middle + 1;
            } else {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<array{int, int}>
     */
    private function ignoredRanges(DocumentParsedEvent $event): array
    {
        $ranges = [];
        $lines = [0];
        $at = 0;
        while (($at = strpos($this->source, "\n", $at)) !== false) {
            $lines[] = ++$at;
        }
        foreach (new NodeIterator($event->getDocument()) as $node) {
            if (!$node instanceof FencedCode && !$node instanceof IndentedCode && !$node instanceof HtmlBlock) {
                continue;
            }
            $start = $node->getStartLine();
            $end = $node->getEndLine();
            if ($start !== null && $end !== null) {
                $ranges[] = [$lines[$start - 1] ?? 0, $lines[$end] ?? strlen($this->source)];
            }
        }
        preg_match_all('/<!--.*?-->/s', $this->source, $comments, PREG_OFFSET_CAPTURE);
        foreach ($comments[0] as [$comment, $at]) {
            $ranges[] = [$at, $at + strlen($comment)];
        }

        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $blocks = $ranges;
        $blockAt = 0;
        $blockCount = count($blocks);
        preg_match_all('/(?<!\\\\)(`+)/', $this->source, $ticks, PREG_OFFSET_CAPTURE);
        $opening = null;
        foreach ($ticks[1] as [$run, $at]) {
            while ($blockAt < $blockCount && $blocks[$blockAt][1] <= $at) {
                $blockAt++;
            }
            if ($blockAt < $blockCount && $blocks[$blockAt][0] <= $at) {
                continue;
            }
            if ($opening === null) {
                $opening = [$at, strlen($run)];
            } elseif (strlen($run) === $opening[1]) {
                $ranges[] = [$opening[0], $at + strlen($run)];
                $opening = null;
            }
        }

        return self::mergedRanges($ranges);
    }

    /**
     * @param array<array{int, int}> $ranges
     *
     * @return array<array{int, int}>
     */
    private static function mergedRanges(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($ranges as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $merged[$last][1] >= $start) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }
}
