<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * GFM's bare URL boundary includes bracketed path text. The library URL parser stops at the first path bracket.
 *
 * @internal
 */
final class GfmUrlParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::oneOf('https://', 'http://', 'ftp://', 'www.', 'mailto:');
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $before = $cursor->peek(-1);
        if ($before !== null && preg_match('/\p{L}/u', $before) === 1) {
            return false;
        }
        $line = $cursor->getLine();
        $start = $cursor->getBytePosition();
        if (substr($line, $start, 7) === 'mailto:') {
            return $this->parseMailto($context, $line, $start);
        }
        $domain = '(?:(?:[\pL\pN_-]+\.)+[\pL\pN-]+|[\pL\pN_-]+|\[[0-9a-f:.]+\])';
        if (preg_match('/\G(?:https?:\/\/|ftp:\/\/|www\.)' . $domain . '(?::[0-9]+)?/iu', $line, $host, 0, $start) !== 1) {
            return false;
        }
        if ($context->getDelimiterStack()->getLastBracket() !== null) {
            $cursor->advanceBy(mb_strlen($host[0], 'UTF-8'));
            $context->getContainer()->appendChild(new Text($host[0]));

            return true;
        }
        $end = $start + strlen($host[0]);
        $length = strlen($line);
        while ($end < $length && !ctype_space($line[$end]) && $line[$end] !== '<') {
            $end++;
        }
        $url = substr($line, $start, $end - $start);
        $url = rtrim($url, '?!.,:*_~');
        if (str_ends_with($url, ';') && preg_match('/&[A-Za-z0-9]+;$/D', $url, $entity, PREG_OFFSET_CAPTURE) === 1) {
            $url = substr($url, 0, $entity[0][1]);
        }
        $opens = substr_count($url, '(');
        $closes = substr_count($url, ')');
        if ($closes > $opens && str_ends_with($url, ')')) {
            $url = substr($url, 0, -($closes - $opens));
        }
        if ($url === '') {
            return false;
        }
        $cursor->advanceBy(mb_strlen($url, 'UTF-8'));
        $href = str_starts_with($url, 'www.') ? 'http://' . $url : $url;
        $href = str_replace(['[', ']'], ['%5B', '%5D'], $href);
        $href = preg_replace_callback('/[\x00-\x1f\x7f]/', static fn (array $m): string => rawurlencode($m[0]), $href) ?? $href;
        if ($context->getContainer() instanceof TableCell) {
            // The table's escaped pipe is a cell delimiter escape, not a literal backslash in the destination.
            $href = str_replace('|', '%7C', $href);
        }
        $context->getContainer()->appendChild(new BareUrlLink($href, $url));

        return true;
    }

    private function parseMailto(InlineParserContext $context, string $line, int $start): bool
    {
        // Use the same address boundary as league/commonmark's GFM email autolink parser.
        if (preg_match('/\Gmailto:[A-Za-z0-9.\-_+]++@[A-Za-z0-9\-_]++\.[A-Za-z0-9\-_.]++/A', $line, $match, 0, $start) !== 1) {
            return false;
        }
        if (str_ends_with($match[0], '-') || str_ends_with($match[0], '_')) {
            return false;
        }
        $url = str_ends_with($match[0], '.') ? substr($match[0], 0, -1) : $match[0];
        if ($context->getDelimiterStack()->getLastBracket() !== null) {
            $context->getCursor()->advanceBy(strlen($url));
            $context->getContainer()->appendChild(new Text($url));

            return true;
        }
        $context->getCursor()->advanceBy(strlen($url));
        $context->getContainer()->appendChild(new BareUrlLink($url, $url));

        return true;
    }
}
