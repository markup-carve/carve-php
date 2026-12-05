<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Delimiter\Delimiter;
use League\CommonMark\Environment\EnvironmentAwareInterface;
use League\CommonMark\Environment\EnvironmentInterface;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * cmark-gfm flanks for `*` and `_` beside `~` (carve#7058): its strikethrough extension makes `~` a skip character, so
 * a run's neighbor is the first character past any `~`, and the line edge when only `~` lies between. Runs with no `~`
 * neighbor are left to the library delimiter parser.
 *
 * @internal
 */
final class StrikeFlankDelimiterParser implements InlineParserInterface, EnvironmentAwareInterface
{
    /**
     * @var int
     */
    private const WHITESPACE = 1;

    /**
     * @var int
     */
    private const PUNCTUATION = 2;

    /**
     * @var int
     */
    private const OTHER = 0;

    private EnvironmentInterface $environment;

    public function setEnvironment(EnvironmentInterface $environment): void
    {
        $this->environment = $environment;
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::oneOf('*', '_');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $character = $inlineContext->getFullMatch();
        $cursor = $inlineContext->getCursor();
        $line = $cursor->getLine();
        $start = $cursor->getBytePosition();
        $end = $start + strspn($line, $character, $start);
        if (($line[$start - 1] ?? '') !== '~' && ($line[$end] ?? '') !== '~') {
            return false;
        }
        $processor = $this->environment->getDelimiterProcessors()->getDelimiterProcessor($character);
        $count = $end - $start;
        if ($processor === null || $count < $processor->getMinLength()) {
            return false;
        }
        $before = self::kindBefore($line, $start);
        $after = self::kindAfter($line, $end);
        $open = $after === self::OTHER || ($after === self::PUNCTUATION && $before !== self::OTHER);
        $close = $before === self::OTHER || ($before === self::PUNCTUATION && $after !== self::OTHER);
        if ($character === '_') {
            [$open, $close] = [
                $open && ($before !== self::OTHER || !$close),
                $close && ($after !== self::OTHER || !$open),
            ];
        }
        $cursor->advanceBy($count);
        $run = str_repeat($character, $count);
        if (!$open && !$close) {
            $inlineContext->getContainer()->appendChild(new Text($run));

            return true;
        }
        $node = new Text($run, ['delim' => true]);
        $inlineContext->getContainer()->appendChild($node);
        $inlineContext->getDelimiterStack()->push(new Delimiter($character, $count, $node, $open, $close, $cursor->getPosition()));

        return true;
    }

    private static function kindBefore(string $line, int $at): int
    {
        while ($at > 0 && $line[$at - 1] === '~') {
            $at--;
        }
        if ($at === 0) {
            return self::WHITESPACE;
        }
        $lead = $at - 1;
        while ($lead > 0 && (ord($line[$lead]) & 0xC0) === 0x80) {
            $lead--;
        }

        return self::kind(substr($line, $lead, $at - $lead));
    }

    private static function kindAfter(string $line, int $at): int
    {
        $at += strspn($line, '~', $at);
        if ($at >= strlen($line)) {
            return self::WHITESPACE;
        }

        return self::kind(mb_substr(substr($line, $at, 4), 0, 1, 'UTF-8'));
    }

    private static function kind(string $char): int
    {
        if (preg_match('/\A\s\z/u', $char) === 1) {
            return self::WHITESPACE;
        }

        return preg_match('/\A[\p{P}\p{S}]\z/u', $char) === 1 ? self::PUNCTUATION : self::OTHER;
    }
}
