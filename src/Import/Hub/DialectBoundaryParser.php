<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Util\Html5EntityDecoder;
use League\CommonMark\Util\RegexHelper;

/**
 * Micromark keeps a character escape or reference out of the surrounding text token, so a dialect pair never spans
 * one. League merges the text, so fence each such character off with boundaries.
 *
 * @internal
 */
final class DialectBoundaryParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('\\\\[!-\\/:-@\\[-`{-~]|' . RegexHelper::PARTIAL_ENTITY);
    }

    public function parse(InlineParserContext $context): bool
    {
        $match = $context->getFullMatch();
        $text = $match[0] === '\\' ? substr($match, 1) : Html5EntityDecoder::decode($match);
        // An unknown entity name is plain text in micromark too.
        if ($text === $match) {
            return false;
        }
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $container = $context->getContainer();
        $container->appendChild(new DialectBoundary());
        $container->appendChild(new Text($text));
        $container->appendChild(new DialectBoundary());

        return true;
    }
}
