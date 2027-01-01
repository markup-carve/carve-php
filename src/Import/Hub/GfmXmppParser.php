<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Autolink\EmailAutolinkParser;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * The `xmpp:` addresses of GFM 6.9 with their resource. Every other address is left to GfmTextEmails.
 *
 * @internal
 */
final class GfmXmppParser implements InlineParserInterface
{
    /**
     * @var string
     */
    private const START = 'xmpp:[A-Za-z0-9.\-_+]++@[A-Za-z0-9\-_]++';

    /**
     * The first form leaves the underscores that close an emphasis around the address.
     *
     * @var string
     */
    private const ADDRESS = '(?:(?<=_)' . self::START
        . '(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-_]*[A-Za-z0-9])?+){1,64}+(?=_++(?![A-Za-z0-9]))'
        . '|(?<![A-Za-z0-9])' . self::START . '(?:\.[A-Za-z0-9][A-Za-z0-9\-_]*+){1,64}+)';

    private readonly EmailAutolinkParser $parser;

    public function __construct()
    {
        $this->parser = new EmailAutolinkParser();
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex(self::ADDRESS)->caseSensitive();
    }

    public function parse(InlineParserContext $context): bool
    {
        return $this->parser->parse($context);
    }
}
