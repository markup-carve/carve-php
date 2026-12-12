<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Reference\Reference;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

/**
 * Micromark limits a GFM footnote label to 999 characters.
 *
 * @internal
 */
final class GfmFootnoteRefParser implements InlineParserInterface, ConfigurationAwareInterface
{
    private ConfigurationInterface $config;

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('\[\^([^\s\]]++)(?:\]|(*SKIP)(*FAIL))');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        [$label] = $inlineContext->getSubMatches();
        if (mb_strlen($label, 'UTF-8') > 999) {
            return false;
        }
        $inlineContext->getCursor()->advanceBy($inlineContext->getFullMatchLength());
        $prefix = $this->config->get('footnote/footnote_id_prefix');
        $inlineContext->getContainer()->appendChild(new FootnoteRef(new Reference(
            $label,
            '#' . (is_string($prefix) ? $prefix : '') . $label,
            $label,
        )));

        return true;
    }

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->config = $configuration;
    }
}
