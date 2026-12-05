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
        $url = self::trimTail($url);
        if (!self::validHost($url, strlen($match[0]))) {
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

    private static function trimTail(string $url): string
    {
        $at = strlen($url) - 1;
        $opens = substr_count($url, '(');
        $closes = substr_count($url, ')');
        while ($at >= 0) {
            $char = $url[$at];
            if ($char === ';') {
                $entityStart = $at - 1;
                while ($entityStart >= 0 && ctype_alpha($url[$entityStart])) {
                    $entityStart--;
                }
                if ($entityStart >= 0 && $entityStart < $at - 1 && $url[$entityStart] === '&') {
                    $at = $entityStart - 1;

                    continue;
                }
            }
            if ($char === ')' && $closes <= $opens) {
                break;
            }
            if (!str_contains('!"\')*,.:;?_~', $char)) {
                break;
            }
            if ($char === ')') {
                $closes--;
            }
            $at--;
        }

        return substr($url, 0, $at + 1);
    }

    private static function validHost(string $url, int $prefixLength): bool
    {
        $host = substr($url, $prefixLength);
        $dots = 0;
        $lastUnderscore = false;
        $previousUnderscore = false;
        foreach (preg_split('//u', $host, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if ($char === '\\') {
                return false;
            }
            if ($char === '.') {
                $previousUnderscore = $lastUnderscore;
                $lastUnderscore = false;
                $dots++;
            } elseif ($char === '_') {
                $lastUnderscore = true;
            } elseif (self::hostBoundary($char)) {
                break;
            }
        }

        return $dots > 10 || (!$lastUnderscore && !$previousUnderscore);
    }

    private static function hostBoundary(string $char): bool
    {
        $code = ord($char[0]);
        if ($code < 128) {
            return $code !== 45 && ($code >= 33 && $code <= 47 || $code >= 58 && $code <= 64
                || $code >= 91 && $code <= 96 || $code >= 123 && $code <= 126);
        }

        return preg_match('/[\p{P}\p{S}\s]/u', $char) === 1;
    }
}
