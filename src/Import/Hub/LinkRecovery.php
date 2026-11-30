<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\EnvironmentInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\AdjacentTextMerger;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Util\LinkParserHelper;
use League\CommonMark\Util\RegexHelper;

/**
 * The 0.1 recovery of an inline link or image whose destination CommonMark refuses (carve#7054): an unmatched `(`
 * before a title or the closing `)` is part of the destination, and an escaped line ending inside an angle destination
 * is kept as `%5C%0A`. Both read the tail again with those characters escaped.
 */
final class LinkRecovery
{
    /**
     * By closing character (behind `<` for an angle destination), the offset an unclosed title already scanned to on the current line.
     *
     * @var array<string, int>
     */
    private array $failedTitleUntil = [];

    private ?Cursor $cursor = null;

    public function __construct(private EnvironmentInterface $environment, private AngleContinuation $continuation)
    {
    }

    /**
     * At a `]` followed by `(`: whether the recovered link or image now stands in place of its opener.
     */
    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        if ($cursor !== $this->cursor) {
            $this->cursor = $cursor;
            $this->failedTitleUntil = [];
        }
        $line = $cursor->getLine();
        $at = $cursor->getBytePosition();
        $tail = $this->angleTail($line, $at, $context->getContainer()->getStartLine()) ?? $this->nativeTail($line, $at);
        if ($tail === null) {
            return false;
        }
        [$escaped, $delta] = $tail;
        $opener = $context->getDelimiterStack()->getLastBracket();
        if ($opener === null || (!$opener->isImage() && !$opener->isActive())) {
            return false;
        }
        $read = new Cursor($escaped);
        $link = self::inlineLinkAndTitle($read);
        if ($link === null) {
            return false;
        }
        $consumed = $read->getBytePosition() - $delta;
        $cursor->advanceBy(1 + mb_strlen(substr($line, $at + 1, $consumed), 'UTF-8'));
        $inline = $opener->isImage() ? new Image($link[0], null, $link[1]) : new Link($link[0], null, $link[1]);
        $opener->getNode()->replaceWith($inline);
        while (($label = $inline->next()) !== null) {
            if ($label instanceof Link) {
                foreach ($label->children() as $child) {
                    $label->insertBefore($child);
                }
                $label->detach();
            } else {
                $inline->appendChild($label);
            }
        }
        $stack = $context->getDelimiterStack();
        $bottom = $opener->getPosition();
        $stack->processDelimiters($bottom, $this->environment->getDelimiterProcessors());
        $stack->removeBracket();
        $stack->removeAll($bottom);
        AdjacentTextMerger::mergeChildNodes($inline);
        if (!$opener->isImage()) {
            $stack->deactivateLinkOpeners();
        }

        return true;
    }

    /**
     * The tail from `(` with each unmatched destination opener escaped, when a title or `)` follows the destination.
     *
     * @return array{string, int}|null The tail and the bytes added to it.
     */
    private function nativeTail(string $line, int $at): ?array
    {
        $length = strlen($line);
        $end = self::afterSpaces($line, $at + 2);
        $open = [];
        for (; $end < $length; $end++) {
            $char = $line[$end];
            if ($char === '\\') {
                $end++;
            } elseif ($char === '(') {
                $open[] = $end;
            } elseif ($char === ')') {
                if ($open === []) {
                    break;
                }
                array_pop($open);
            } elseif (self::isSpace($char)) {
                break;
            }
        }
        if ($open === [] || $end >= $length || $line[$end] === ')' || !$this->closesAfterTitle($line, $end, false)) {
            return null;
        }
        $tail = '';
        $from = $at + 1;
        foreach ($open as $paren) {
            $tail .= substr($line, $from, $paren - $from) . '\\';
            $from = $paren;
        }

        return [$tail . substr($line, $from), count($open)];
    }

    /**
     * The tail from `(` with each escaped line ending of an angle destination spelled `%5C%0A`.
     *
     * @return array{string, int}|null The tail and the bytes added to it.
     */
    private function angleTail(string $line, int $at, ?int $startLine): ?array
    {
        if (!str_contains($line, "\\\n")) {
            return null;
        }
        $start = $at + 2;
        $start += strspn($line, " \t", $start);
        if (($line[$start] ?? '') !== '<') {
            return null;
        }
        $length = strlen($line);
        $breaks = [];
        for ($index = $start + 1; $index < $length; $index++) {
            $char = $line[$index];
            if ($char === '>') {
                break;
            }
            if ($char === '<' || $char === "\n" || $char === "\r") {
                return null;
            }
            if ($char === '\\' && ($line[$index + 1] ?? '') === "\n") {
                $breaks[] = $index;
                $index++;
            } elseif ($char === '\\') {
                $index++;
            }
        }
        if ($index >= $length || $breaks === [] || !$this->closesAfterTitle($line, $index + 1, true)) {
            return null;
        }
        $tail = '';
        $from = $at + 1;
        $labelLine = $startLine === null ? null : $startLine + substr_count($line, "\n", 0, $at);
        foreach ($breaks as $slash) {
            $next = strcspn($line, "\n", $slash + 2);
            $spelling = $labelLine === null ? null : $this->continuation->spelling(
                $labelLine,
                $startLine + substr_count($line, "\n", 0, $slash),
                substr($line, $slash + 2, $next),
            );
            $tail .= substr($line, $from, $slash - $from) . ($spelling ?? '%5C%0A');
            $from = $slash + 2;
        }
        $tail .= substr($line, $from);

        return [$tail, strlen($tail) - (strlen($line) - $at - 1)];
    }

    private function closesAfterTitle(string $line, int $end, bool $angle): bool
    {
        $at = self::afterSpaces($line, $end);
        $quote = $line[$at] ?? '';
        if ($quote === ')') {
            return true;
        }
        if ($quote !== '"' && $quote !== "'" && $quote !== '(') {
            return false;
        }
        $at++;
        $close = $quote === '(' ? ')' : $quote;
        $key = ($angle ? '<' : '') . $close;
        if ($at < ($this->failedTitleUntil[$key] ?? 0)) {
            return false;
        }
        $length = strlen($line);
        while ($at < $length && $line[$at] !== $close) {
            if ($line[$at] === '\\') {
                $at++;
            }
            $at++;
        }
        $closes = ($line[$at] ?? '') === $close && ($line[self::afterSpaces($line, $at + 1)] ?? '') === ')';
        if (!$closes) {
            $this->failedTitleUntil[$key] = $at;
        }

        return $closes;
    }

    private static function afterSpaces(string $line, int $at): int
    {
        return $at + strspn($line, " \t\n\r", $at);
    }

    private static function isSpace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r";
    }

    /**
     * League's inline link tail reading, from the `(`.
     *
     * @return array{string, string}|null The destination and the title.
     */
    private static function inlineLinkAndTitle(Cursor $cursor): ?array
    {
        $cursor->advanceBy(1);
        $cursor->advanceToNextNonSpaceOrNewline();
        $start = $cursor->getBytePosition();
        if (LinkParserHelper::parseLinkDestination($cursor) === null) {
            return null;
        }
        $authored = substr($cursor->getLine(), $start, $cursor->getBytePosition() - $start);
        if (str_starts_with($authored, '<')) {
            $authored = substr($authored, 1, -1);
        }
        // As AuthoredDestinations keeps a recognized destination: unescaped, never percent-encoded again.
        $destination = str_replace([' ', "\t"], ['%20', '%09'], RegexHelper::unescape($authored));
        $cursor->advanceToNextNonSpaceOrNewline();
        $title = '';
        if (preg_match(RegexHelper::REGEX_WHITESPACE_CHAR, (string)$cursor->peek(-1)) === 1) {
            $title = LinkParserHelper::parseLinkTitle($cursor) ?? '';
        }
        $cursor->advanceToNextNonSpaceOrNewline();
        if ($cursor->getCurrentCharacter() !== ')') {
            return null;
        }
        $cursor->advanceBy(1);

        return [$destination, $title];
    }
}
