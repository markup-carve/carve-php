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
 * before a title or the closing `)` is part of the destination. Read the tail again with those openers escaped.
 */
final class LinkRecovery
{
    /**
     * By closing character, the offset an unclosed title already scanned to on the current line.
     *
     * @var array<string, int>
     */
    private array $failedTitleUntil = [];

    private ?Cursor $cursor = null;

    private ?ParenRuns $runs = null;

    public function __construct(private EnvironmentInterface $environment)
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
            $this->runs = null;
        }
        $opener = $context->getDelimiterStack()->getLastBracket();
        if ($opener === null || (!$opener->isImage() && !$opener->isActive())) {
            return false;
        }
        $line = $cursor->getLine();
        $at = $cursor->getBytePosition();
        $tail = $this->nativeTail($line, $at);
        if ($tail === null) {
            return false;
        }
        [$escaped, $delta] = $tail;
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
     * The tail from `(` to the closing `)` with each unmatched destination opener escaped, when a title or `)` follows
     * the destination.
     *
     * @return array{string, int}|null The tail and the bytes added to it.
     */
    private function nativeTail(string $line, int $at): ?array
    {
        $this->runs ??= new ParenRuns($line);
        $span = $this->runs->destination($at + 1);
        if ($span === null) {
            return null;
        }
        [$end, $run, $from] = $span;
        $close = $this->closingParen($line, $end);
        if ($close === null) {
            return null;
        }
        $open = $this->runs->openers($run, $from);
        $tail = '';
        $from = $at + 1;
        foreach ($open as $paren) {
            $tail .= substr($line, $from, $paren - $from) . '\\';
            $from = $paren;
        }

        return [$tail . substr($line, $from, $close + 1 - $from), count($open)];
    }

    /**
     * The offset of the `)` that closes the link after an optional title, from the end of the destination.
     */
    private function closingParen(string $line, int $end): ?int
    {
        $at = self::afterSpaces($line, $end);
        $quote = $line[$at] ?? '';
        if ($quote === ')') {
            return $at;
        }
        if ($quote !== '"' && $quote !== "'" && $quote !== '(') {
            return null;
        }
        $at++;
        $close = $quote === '(' ? ')' : $quote;
        $key = $close;
        if ($at < ($this->failedTitleUntil[$key] ?? 0)) {
            return null;
        }
        $length = strlen($line);
        while ($at < $length && $line[$at] !== $close) {
            if ($line[$at] === '\\') {
                $at++;
            }
            $at++;
        }
        $paren = self::afterSpaces($line, $at + 1);
        if (($line[$at] ?? '') === $close && ($line[$paren] ?? '') === ')') {
            return $paren;
        }
        $this->failedTitleUntil[$key] = $at;

        return null;
    }

    private static function afterSpaces(string $line, int $at): int
    {
        return $at + strspn($line, " \t\n\r", $at);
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
