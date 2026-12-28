<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Delimiter\Bracket;
use League\CommonMark\Environment\EnvironmentInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\AdjacentTextMerger;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Puts a link or image in place of its opening bracket, with the inlines behind the bracket as its content.
 *
 * @internal
 */
final class BracketWrap
{
    public function __construct(private readonly EnvironmentInterface $environment)
    {
    }

    public function wrap(InlineParserContext $context, Bracket $opener, string $url, string $title): AbstractWebResource
    {
        $inline = $opener->isImage() ? new Image($url, null, $title) : new Link($url, null, $title);
        $opener->getNode()->replaceWith($inline);
        while (($label = $inline->next()) !== null) {
            if ($label instanceof Link) {
                foreach ($label->children() as $child) {
                    $label->insertBefore($child);
                }
                $label->detach();
            } else {
                $inline->appendChild($label);
            }
        }
        $stack = $context->getDelimiterStack();
        $bottom = $opener->getPosition();
        $stack->processDelimiters($bottom, $this->environment->getDelimiterProcessors());
        $stack->removeBracket();
        $stack->removeAll($bottom);
        AdjacentTextMerger::mergeChildNodes($inline);
        if (!$opener->isImage()) {
            $stack->deactivateLinkOpeners();
        }

        return $inline;
    }
}
