<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use MarkupCarve\Carve\Import\HtmlNode;
use MarkupCarve\Carve\Import\HtmlParser;

/**
 * The alt text of an image as Markdown and GFM import keep it. carve#7052: a footnote call renders as a number the alt
 * drops; the 0.1 importer and C2-I-074 keep the authored `[^label]`. carve-js#5815: raw HTML is markup, not alt text,
 * so only the plain string of the description stays (CommonMark 6.4).
 *
 * @internal
 */
final class ImageAltText
{
    public function register(Environment $environment, bool $gfm, string $input): void
    {
        if (str_contains($input, '![') && ($gfm || str_contains($input, '<'))) {
            // After the orphan pass and before the numbering.
            $environment->addEventListener(DocumentParsedEvent::class, [self::class, 'onDocumentParsed'], 25);
        }
    }

    public static function onDialectParsed(DocumentParsedEvent $event): void
    {
        $found = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof MarkdownDialectInline && self::inImage($node)) {
                $found[] = $node;
            }
        }
        foreach ($found as $node) {
            $node->replaceWith(new Text(self::plainText(HtmlParser::parse($node->html))));
        }
    }

    private static function plainText(HtmlNode $node): string
    {
        if ($node->isText()) {
            return $node->name;
        }
        if ($node->has('data-carve-raw')) {
            return '';
        }
        $text = '';
        foreach ($node->children as $child) {
            $text .= self::plainText($child);
        }

        return $text;
    }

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
