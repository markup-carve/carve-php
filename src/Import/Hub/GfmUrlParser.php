<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * GFM's bare URL boundary includes bracketed path text. The library URL parser stops at the first path bracket.
 */
final class GfmUrlParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::oneOf('https://', 'http://', 'ftp://', 'www.');
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        if (!in_array($cursor->peek(-1), [null, ' ', "\t", "\n", "\r", '*', '_', '~', '(', '<'], true)) {
            return false;
        }
        $line = $cursor->getLine();
        $start = $cursor->getBytePosition();
        $domain = '(?:(?:[\pL\pN_-]+\.)+[\pL\pN-]+|[\pL\pN_-]+|\[[0-9a-f:.]+\])';
        if (preg_match('/\G(?:https?:\/\/|ftp:\/\/|www\.)' . $domain . '(?::[0-9]+)?/iu', $line, $host, 0, $start) !== 1) {
            return false;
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
        $href = str_replace(
            ['[', ']', '>', '\\', '"', '^', '`', '{', '|', '}'],
            ['%5B', '%5D', '%3E', '%5C', '%22', '%5E', '%60', '%7B', '%7C', '%7D'],
            $href,
        );
        $href = preg_replace('/%(?![A-Za-z0-9]{2})/', '%25', $href) ?? $href;
        $link = new Link($href, $url);
        $link->data->set('carve-bare-url', true);
        $context->getContainer()->appendChild($link);

        return true;
    }
}
