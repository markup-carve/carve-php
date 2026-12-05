<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\Footnote\Parser\FootnoteRefParser;
use League\Config\ConfigurationBuilderInterface;

/**
 * The library's footnote extension without its start parser, which would accept a definition `FootnoteStartParser`
 * refused, with `GfmNotes` for its orphan and gather passes and `GfmNoteNumbers` for its numbering. The hub registers the
 * start parser and the renderers.
 *
 * @internal
 */
final class GfmFootnoteExtension implements ConfigurableExtensionInterface
{
    /**
     * @param array<string, string> $externalLabels Folded labels of definitions in the containing document.
     */
    public function __construct(private readonly array $externalLabels = [])
    {
    }

    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        (new FootnoteExtension())->configureSchema($builder);
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addInlineParser(new FootnoteRefParser(), 51);
        $environment->addEventListener(DocumentParsedEvent::class, [new GfmNotes($this->externalLabels), 'onDocumentParsed'], 30);
        $environment->addEventListener(DocumentParsedEvent::class, [GfmNoteNumbers::class, 'onDocumentParsed'], 20);
    }
}
