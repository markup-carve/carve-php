<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * An angle autolink decodes its character references once, as cmark-gfm and the 0.1 importer read it (carve#7111); the
 * library keeps them as text. The href holds the decoded value, as the authored destination restore leaves it.
 */
final class AngleAutolinkParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('<([A-Za-z][A-Za-z0-9.+-]{1,31}:[^<>\x00-\x20&]*&[^<>\x00-\x20]*)>');
    }

    public function parse(InlineParserContext $context): bool
    {
        $raw = $context->getSubMatches()[0];
        $url = Entities::decode($raw);
        // Without a reference that decodes, the autolink keeps its own spelling.
        if ($url === $raw) {
            return false;
        }
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $context->getContainer()->appendChild(new Link($url, $url));

        return true;
    }
}
