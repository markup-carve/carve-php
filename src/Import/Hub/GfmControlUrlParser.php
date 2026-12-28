<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Recover the control-led HTTP literal that cmark-gfm accepts (carve#4929).
 *
 * @internal
 */
final class GfmControlUrlParser implements InlineParserInterface
{
    private readonly GfmUrlBounds $bounds;

    public function __construct()
    {
        $this->bounds = new GfmUrlBounds();
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('https?:\/\/[\x01-\x08\x0e-\x1f]');
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $before = $cursor->peek(-1);
        if ($before !== null && preg_match('/[A-Za-z]/', $before) === 1) {
            return false;
        }
        if ($context->getDelimiterStack()->getLastBracket() !== null) {
            return false;
        }
        $line = $cursor->getLine();
        $start = $cursor->getBytePosition();
        if (preg_match('/\Ghttps?:\/\/[\x01-\x08\x0e-\x1f]/i', $line, $match, 0, $start) !== 1) {
            return false;
        }
        $end = $start + strlen($match[0]);
        $length = strlen($line);
        while ($end < $length && !ctype_space($line[$end]) && $line[$end] !== '<') {
            $end++;
        }
        $url = substr($line, $start, $end - $start);
        $url = $this->bounds->trimTail($url);
        if (!$this->validHost($url, strlen($match[0]))) {
            return false;
        }
        $cursor->advanceBy(mb_strlen($url, 'UTF-8'));
        $href = preg_replace_callback('/[\x00-\x1f\x7f]|\p{White_Space}/u', static fn (array $m): string => rawurlencode($m[0]), $url);
        $href = str_replace(['[', ']'], ['%5B', '%5D'], $href ?? $url);
        if ($context->getContainer() instanceof TableCell) {
            $href = str_replace('|', '%7C', $href);
        }
        $context->getContainer()->appendChild(new BareUrlLink($href, $url));

        return true;
    }

    private function validHost(string $url, int $prefixLength): bool
    {
        $host = $this->bounds->host($url, $prefixLength);

        return ($url[$prefixLength + strlen($host)] ?? '') !== '\\' && $this->bounds->validHost($host);
    }
}
