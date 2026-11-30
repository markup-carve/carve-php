<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * The alt text of an image as GFM import keeps it. carve#7052: a footnote call renders as a number the alt drops; the
 * 0.1 importer and C2-I-074 keep the authored `[^label]`. carve-js#5815: raw HTML is markup, not alt text, so only
 * the plain string of the description stays (GFM 6.4).
 */
final class ImageAltText
{
    public static function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $found = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if (($node instanceof FootnoteRef || $node instanceof HtmlInline) && self::inImage($node)) {
                $found[] = $node;
            }
        }
        foreach ($found as $node) {
            if ($node instanceof FootnoteRef) {
                $node->replaceWith(new Text('[^' . $node->getReference()->getLabel() . ']'));
            } else {
                $node->detach();
            }
        }
    }

    private static function inImage(Node $node): bool
    {
        for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof Image) {
                return true;
            }
        }

        return false;
    }
}
