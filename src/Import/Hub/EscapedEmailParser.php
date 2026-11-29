<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * The 0.1 GFM importer recognized email links behind an escaped punctuation mark inside angle brackets. The angles
 * stay literal, while the unescaped address becomes a link.
 */
final class EscapedEmailParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('<((?:[A-Za-z0-9.!#$%&\'*+\/=\?^_`{|}~-]|\\\\[!#$%&\'*+\/=\?^_`{|}~-])+@[A-Za-z0-9.-]+)>');
    }

    public function parse(InlineParserContext $context): bool
    {
        $match = $context->getMatches()[1] ?? '';
        if (!str_contains($match, '\\') || preg_match('/\\\\[[:punct:]]/', $match) !== 1) {
            return false;
        }
        $email = preg_replace('/\\\\([[:punct:]])/', '$1', $match) ?? $match;
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $container = $context->getContainer();
        $container->appendChild(new Text('<'));
        $container->appendChild(new Link('mailto:' . $email, $email));
        $container->appendChild(new Text('>'));

        return true;
    }
}
