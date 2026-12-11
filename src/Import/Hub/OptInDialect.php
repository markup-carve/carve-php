<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Highlight\Mark;
use League\CommonMark\Extension\Highlight\MarkRenderer;

/**
 * Register the optional Markdown text-token pair dialects.
 *
 * @internal
 */
final class OptInDialect
{
    public function register(Environment $environment, bool $highlight, bool $superscript, int $priority): void
    {
        if ($highlight || $superscript) {
            $environment->addInlineParser(new DialectBoundaryParser(), $priority);
        }
        if ($highlight && !$superscript) {
            $environment->addEventListener(DocumentParsedEvent::class, [new DialectHighlight(), 'apply'], $priority);
        }
        if ($highlight) {
            $environment->addRenderer(Mark::class, new MarkRenderer());
        }
        if ($superscript) {
            $environment->addEventListener(DocumentParsedEvent::class, [new DialectSuperscript($highlight), 'apply'], $priority);
            $environment->addRenderer(DialectSuperscriptNode::class, new DialectSuperscriptRenderer());
        }
    }
}
