<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Parser\Inline\AutolinkParser;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Util\UrlEncoder;

/**
 * carve#7070: an angle autolink keeps its authored form (C2-H-186 `data-carve-autolink`), where the native autolink can
 * spell its text: no backslash, backtick or `](` in it.
 */
final class GfmAutolinkParser implements InlineParserInterface
{
    private AutolinkParser $inner;

    public function __construct()
    {
        $this->inner = new AutolinkParser();
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return $this->inner->getMatchDefinition();
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        if (!$this->inner->parse($inlineContext)) {
            return false;
        }
        $link = $inlineContext->getContainer()->lastChild();
        $label = $link?->firstChild();
        $text = $label instanceof Text ? $label->getLiteral() : null;
        if ($link instanceof Link && $text !== null && strpbrk($text, '\\`') === false && !str_contains($text, '](')) {
            $link->data->set('attributes/data-carve-autolink', '');
            // The URI keeps its authored spelling, as the autolink writes it back (carve#7258).
            if ($link->getUrl() !== $text && UrlEncoder::unescapeAndEncode($text) === $link->getUrl()) {
                $link->setUrl($text);
            }
        }

        return true;
    }
}
