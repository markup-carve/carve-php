<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\EnvironmentAwareInterface;
use League\CommonMark\Environment\EnvironmentInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use WeakMap;

/**
 * League's bracket parser, keeping the authored destination of each inline link or image it builds, so that only the
 * destination of an actual link restores that link's spelling.
 */
final class AuthoredLinkParser implements InlineParserInterface, EnvironmentAwareInterface
{
    /**
     * @var \WeakMap<\League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource, string|null>
     */
    public WeakMap $destinations;

    private CloseBracketParser $brackets;

    public function __construct()
    {
        $this->brackets = new CloseBracketParser();
        $this->destinations = new WeakMap();
    }

    public function setEnvironment(EnvironmentInterface $environment): void
    {
        $this->brackets->setEnvironment($environment);
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::string(']');
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        // Any other bracket is league's own parser's to read.
        if ($cursor->peek() !== '(') {
            return false;
        }
        $at = $cursor->getBytePosition();
        // Do what the engine does with an unmatched `]`, so league's own bracket parser never retries it.
        if (!$this->brackets->parse($context)) {
            $context->getContainer()->appendChild(new Text(']'));
            $cursor->advanceBy(1);

            return true;
        }
        $link = $context->getContainer()->lastChild();
        if ($link instanceof AbstractWebResource) {
            $this->destinations[$link] = AuthoredDestinations::readDestination($cursor->getLine(), $at + 2);
        }

        return true;
    }
}
