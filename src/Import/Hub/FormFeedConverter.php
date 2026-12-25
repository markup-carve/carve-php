<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/**
 * The library's `MarkdownConverter` for repeated use, with trailing form feeds kept.
 *
 * @internal
 */
final class FormFeedConverter
{
    public function __construct(private Environment $environment)
    {
    }

    public function convert(string $markdown): string
    {
        return (string)(new HtmlRenderer($this->environment))->renderDocument($this->parse($markdown));
    }

    public function parse(string $markdown): Document
    {
        $parser = new MarkdownParser($this->environment);
        $document = $parser->parse($markdown);
        if (str_contains($markdown, "\f")) {
            (new TrailingFormFeeds(false))->restore($parser);
        }

        return $document;
    }
}
