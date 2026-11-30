<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Reference\ReferenceInterface;
use League\CommonMark\Util\RegexHelper;
use League\CommonMark\Util\UrlEncoder;

/**
 * CommonMark encodes destinations before rendering HTML. Recover them from the corresponding GFM destination token,
 * rather than from arbitrary matching text elsewhere in the document.
 */
final class AuthoredDestinations
{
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

    private ?Node $document = null;

    private bool $hasReferences;

    public function __construct(private string $source, private InlineLinkParser $links)
    {
        $this->hasCode = str_contains($source, '`') || str_contains($source, '<')
            || str_contains($source, "\t") || str_contains($source, '    ') || str_contains($source, '~~~');
        $this->hasReferences = str_contains($source, ']:');
    }

    /**
     * Whether any destination could have been encoded: a resource, definition or angle autolink holding `%`, a
     * character CommonMark escapes, or a non-ASCII byte. Without one there is nothing to restore.
     */
    public static function mayEncode(string $source): bool
    {
        for ($at = strpos($source, ']('); $at !== false; $at = strpos($source, '](', $at + 2)) {
            if (self::encodedResourceAt($source, $at + 2)) {
                return true;
            }
        }
        $url = '%"\\\\^`{|}\[\]\x7f-\xff';
        $chars = '<>' . $url;
        $definition = '/^[ \t>]*+\[(?!\^)(?:[^\]\\\\\n]|\\\\.|\n(?![ \t>]*\r?\n))++\]:[ \t]*+\r?\n?[^\n' . $chars . ']*+[' . $chars . ']/m';
        $autolink = '/<[A-Za-z][A-Za-z0-9+.-]{1,31}:[^\s<>' . $url . ']*+[' . $url . ']/';

        return (str_contains($source, ']:') && preg_match($definition, $source) === 1)
            || (str_contains($source, '<') && preg_match($autolink, $source) === 1);
    }

    /**
     * A bare destination ends at whitespace or its unbalanced `)`; `]` counts as encoded, so scans never overlap.
     */
    private static function encodedResourceAt(string $source, int $at): bool
    {
        static $stops = null;
        $stops ??= " \t\n()%\"<>\\^`{|}[]" . implode('', array_map('chr', range(0x7f, 0xff)));
        $length = strlen($source);
        $at += strspn($source, " \t\n", $at);
        $depth = 0;
        while (($at += strcspn($source, $stops, $at)) < $length) {
            $char = $source[$at];
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                if ($depth-- === 0) {
                    return false;
                }
            } else {
                return !str_contains(" \t\n", $char);
            }
            $at++;
        }

        return false;
    }

    public function restore(DocumentParsedEvent $event): void
    {
        $this->document = $event->getDocument();
        foreach ($this->document->iterator() as $node) {
            if ($node instanceof AbstractWebResource && !$node instanceof BareUrlLink && str_contains($node->getUrl(), '%')) {
                $this->restoreNode($node);
            }
        }
    }

    private function restoreNode(AbstractWebResource $node): void
    {
        $url = $node->getUrl();
        $reference = $this->hasReferences && $node->data->has('reference') ? $node->data->get('reference') : null;
        $authored = $reference instanceof ReferenceInterface
            ? $this->fromReference($reference, $url)
            : $this->fromInline($node, $url);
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
        foreach ($this->definitions()[self::label($reference->getLabel())] ?? [] as [$line, $at]) {
            if ($this->hasCode && $this->inCode($at)) {
                continue;
            }
            $start = strpos($line, ']:');
            $lineEnd = $start === false ? false : strpos($line, "\n", $start);
            if ($start !== false && $lineEnd !== false && trim(substr($line, $start + 2, $lineEnd - $start - 2)) === '') {
                $start = $lineEnd - 1;
            }
            $authored = $start === false ? null : self::readDestination($line, $start + 2);
            if ($authored !== null && self::matches($authored, $url)) {
                $this->referenceDestinations[$id] = Entities::unescape($authored);

                return $this->referenceDestinations[$id];
            }
        }

        return null;
    }

    private static function label(string $label): string
    {
        return mb_strtolower(trim((string)preg_replace('/(?:\r?\n[ \t>]*|[ \t])+/', ' ', $label)));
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
            '/^ {0,3}(?:> ?)* {0,3}\[((?:[^\r\n]|\r?\n(?![ \t>]*\r?\n))+?)\]:[^\r\n]*(?:\r?\n[ \t]+[^\r\n]+)?/m',
            $this->source,
            $matches,
            PREG_OFFSET_CAPTURE,
        );
        foreach ($matches[0] as $i => [$line, $at]) {
            if ($this->continuesParagraph($at)) {
                continue;
            }
            $this->definitions[self::label($matches[1][$i][0])][] = [$line, $at];
        }

        return $this->definitions;
    }

    /**
     * A definition cannot interrupt a paragraph: the line before it holds text that is no block of its own.
     */
    private function continuesParagraph(int $at): bool
    {
        return self::continuesParagraphIn($this->source, $at);
    }

    /**
     * Whether the line at `$at` of `$source` continues a paragraph.
     */
    public static function continuesParagraphIn(string $source, int $at): bool
    {
        if ($at === 0) {
            return false;
        }
        // The previous line ends at `$at - 1`; search back from just before it without copying the prefix.
        $start = $at >= 2 ? strrpos($source, "\n", $at - 2 - strlen($source)) : false;
        $from = $start === false ? 0 : $start + 1;
        $previous = (string)preg_replace('/\A {0,3}(?:> ?)*/', '', substr($source, $from, max(0, $at - 1 - $from)));

        $block = '/\A {0,3}(?:\[[^\]]+\]:|#{1,6}(?:[ \t]|\z)|`{3,}|~{3,}|(?:[-*_][ \t]*){3,}\z|=+[ \t]*\z|[ \t])/';

        return trim($previous) !== '' && preg_match($block, $previous) !== 1;
    }

    /**
     * The destination the bracket parser recorded, or the text of an angle autolink.
     */
    private function fromInline(AbstractWebResource $node, string $url): ?string
    {
        if (isset($this->links->destinations[$node]) || $this->links->destinations->offsetExists($node)) {
            $authored = $this->links->destinations[$node];

            return $authored !== null && self::matches($authored, $url) ? Entities::unescape($authored) : null;
        }
        $text = $node->firstChild();
        if (!$text instanceof Text || $text->next() !== null) {
            return null;
        }

        return self::matches($text->getLiteral(), $url, true) ? $text->getLiteral() : null;
    }

    private static function matches(string $authored, string $url, bool $autolink = false): bool
    {
        if ($authored === $url || rawurldecode($url) === $authored) {
            return true;
        }

        if ($autolink) {
            return UrlEncoder::unescapeAndEncode($authored) === $url;
        }

        // The library's own reading of a definition decodes references after escapes (carve#7028).
        return UrlEncoder::unescapeAndEncode(Entities::unescape($authored)) === $url
            || UrlEncoder::unescapeAndEncode(RegexHelper::unescape($authored)) === $url;
    }

    public static function readAngle(string $source, int $at): ?string
    {
        $end = $at + 1;
        $length = strlen($source);
        while (($end += strcspn($source, "<>\n\\", $end)) < $length && $source[$end] === '\\') {
            $end += ctype_punct($source[$end + 1] ?? '') ? 2 : 1;
        }
        if (($source[$end] ?? '') !== '>') {
            return null;
        }

        return substr($source, $at + 1, $end - $at - 1);
    }

    public static function readDestination(string $source, int $at): ?string
    {
        $length = strlen($source);
        while ($at < $length && ($source[$at] === ' ' || $source[$at] === "\t" || $source[$at] === "\n")) {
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
            // C2-I-010 reads only an escaped ASCII punctuation character as one.
            if ($char === '\\' && ctype_punct($source[$at + 1] ?? '')) {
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
        $this->ignored ??= $this->document === null ? [] : $this->ignoredRanges($this->document);
        $ranges = $this->ignored;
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
    private function ignoredRanges(Node $document): array
    {
        $ranges = [];
        $lines = [0];
        $at = 0;
        while (($at = strpos($this->source, "\n", $at)) !== false) {
            $lines[] = ++$at;
        }
        foreach ($document->iterator() as $node) {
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
        $runs = [];
        foreach ($ticks[1] as [$run, $at]) {
            while ($blockAt < $blockCount && $blocks[$blockAt][1] <= $at) {
                $blockAt++;
            }
            if ($blockAt >= $blockCount || $blocks[$blockAt][0] > $at) {
                $runs[] = [$at, strlen($run)];
            }
        }

        return self::mergedRanges([...$ranges, ...self::codeSpans($runs)]);
    }

    /**
     * A backtick run opens a code span closed by the next run of the same length; an unclosed run is text.
     *
     * @param array<array{int, int}> $runs Offset and length of each run.
     *
     * @return array<array{int, int}>
     */
    private static function codeSpans(array $runs): array
    {
        $next = [];
        $following = [];
        for ($i = count($runs) - 1; $i >= 0; $i--) {
            $following[$i] = $next[$runs[$i][1]] ?? null;
            $next[$runs[$i][1]] = $i;
        }
        $spans = [];
        $count = count($runs);
        for ($i = 0; $i < $count; $i++) {
            $close = $following[$i];
            if ($close !== null) {
                $spans[] = [$runs[$i][0], $runs[$close][0] + $runs[$close][1]];
                $i = $close;
            }
        }

        return $spans;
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
