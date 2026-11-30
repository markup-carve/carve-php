<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\EnvironmentAwareInterface;
use League\CommonMark\Environment\EnvironmentInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Util\LinkParserHelper;
use League\CommonMark\Util\RegexHelper;

/**
 * The library's link parser, with an inline link's destination and title read again from its source: escapes and
 * references in one pass (carve#7028), and an explicit empty title kept (carve#7071).
 */
final class InlineLinkParser implements InlineParserInterface, EnvironmentAwareInterface
{
    private CloseBracketParser $inner;

    public function __construct()
    {
        $this->inner = new CloseBracketParser();
    }

    public function setEnvironment(EnvironmentInterface $environment): void
    {
        $this->inner->setEnvironment($environment);
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::string(']');
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $start = $cursor->getBytePosition();
        $block = $context->getContainer();
        if (!$this->inner->parse($context)) {
            // As the engine adds an unparsed character; the library parser after this one must not read the bracket again.
            $last = $block->lastChild();
            if ($last instanceof Text && !$last->data->has('delim')) {
                $last->append(']');
            } else {
                $block->appendChild(new Text(']'));
            }
            $cursor->advance();

            return true;
        }
        $link = $block->lastChild();
        $source = substr($cursor->getLine(), $start, $cursor->getBytePosition() - $start);
        if (($link instanceof Link || $link instanceof Image) && str_starts_with($source, '](') && self::needsRereading($source)) {
            self::reread($link, substr($source, 2));
        }

        return true;
    }

    private static function needsRereading(string $source): bool
    {
        return (str_contains($source, '\\') && str_contains($source, '&'))
            || preg_match('/(?:""|\'\'|\(\))[ \t\n]*\)\z/', $source) === 1;
    }

    private static function reread(AbstractWebResource $link, string $source): void
    {
        $cursor = new Cursor(Entities::escapesAsReferences($source));
        $cursor->advanceToNextNonSpaceOrNewline();
        $url = LinkParserHelper::parseLinkDestination($cursor);
        if ($url === null) {
            return;
        }
        $cursor->advanceToNextNonSpaceOrNewline();
        $previous = $cursor->peek(-1);
        $title = $previous !== null && preg_match(RegexHelper::REGEX_WHITESPACE_CHAR, $previous) === 1
            ? LinkParserHelper::parseLinkTitle($cursor)
            : null;
        $link->setUrl($url);
        if ($link instanceof Link || $link instanceof Image) {
            $link->setTitle($title);
        }
        if ($title === '') {
            $link->data->set('attributes/title', '');
        }
    }
}
