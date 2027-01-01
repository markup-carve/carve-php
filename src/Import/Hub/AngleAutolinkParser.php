<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Parser\Inline\AutolinkParser;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Inline\Scanner;

/**
 * An angle autolink decodes its character references once, as cmark-gfm and the 0.1 importer read it (carve#7111); the
 * library keeps them as text. It keeps its authored form (C2-H-186 `data-carve-autolink`) where Carve reads an autolink
 * there (C2-I-073); every other one is a link (carve#7476).
 *
 * @internal
 */
final class AngleAutolinkParser implements InlineParserInterface
{
    /**
     * Marks the link of an angle autolink.
     *
     * @var string
     */
    public const ANGLE = 'carveAngle';

    public function getMatchDefinition(): InlineParserMatch
    {
        return (new AutolinkParser())->getMatchDefinition();
    }

    public function parse(InlineParserContext $context): bool
    {
        $raw = substr($context->getFullMatch(), 1, -1);
        if (str_contains($raw, "\x7f")) {
            // CommonMark allows no ASCII control here; the library parser after this one would accept it.
            $context->getCursor()->advance();
            $context->getContainer()->appendChild(new Text('<'));

            return true;
        }
        $text = Entities::decode($raw);
        $url = $context->getMatches()[1] === '' ? $text : 'mailto:' . $text;
        if ($context->getContainer() instanceof TableCell) {
            $url = str_replace('|', '%7C', $url);
        }
        $link = new Link(preg_replace_callback(
            '/[\x00-\x1f\x7f-\x{9f}\p{White_Space}]/u',
            static fn (array $m): string => rawurlencode($m[0]),
            $url,
        ) ?? $url, $text);
        $link->data->set(self::ANGLE, true);
        // A denied destination is no link, and only a link without a carrier falls back to its text (C2-M-051).
        $allowed = UrlPolicy::passes($url, EngineOptions::from([]));
        if ($allowed && $text === $raw && !str_contains($text, '](') && (Scanner::isUrl($text) || Scanner::isEmail($text))) {
            $link->data->set('attributes/data-carve-autolink', '');
        }
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $context->getContainer()->appendChild($link);

        return true;
    }
}
