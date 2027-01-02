<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Reads the `<code>` of the Markdown export as a code span. The export writes each ASCII punctuation character in it as
 * a reference, so nothing in it can be Markdown; a `<code>` around anything else stays raw HTML.
 *
 * @internal
 */
final class CodeElementParser implements InlineParserInterface
{
    /**
     * @var string
     */
    private const ELEMENT = '<code>((?:'
        . '[^\x00\t\n\r\x21-\x2f\x3a-\x40\x5b-\x60\x7b-\x7f]|<!---->&#10;<!---->|&#64;<!---->|&#[0-9]{1,7};)++)<\/code>';

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex(self::ELEMENT)->caseSensitive();
    }

    public function parse(InlineParserContext $context): bool
    {
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $content = str_replace('<!---->', '', $context->getMatches()[1]);
        $context->getContainer()->appendChild(new Code(Entities::decode($content)));

        return true;
    }
}
