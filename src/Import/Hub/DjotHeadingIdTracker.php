<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Heading;
use Djot\Node\Inline\Code;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Math;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Symbol;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Renderer\HeadingIdTracker;

/**
 * Djot.js includes image alt text in an implicit heading reference's label. The PHP library includes it in the id,
 * but omits it from that label. Keep the library's text reading for headings without images.
 */
final class DjotHeadingIdTracker extends HeadingIdTracker
{
    public function getPlainText(Node $node): string
    {
        return $node instanceof Heading && self::hasImage($node) ? self::text($node) : parent::getPlainText($node);
    }

    private static function hasImage(Node $node): bool
    {
        foreach ($node->getChildren() as $child) {
            if ($child instanceof Image || self::hasImage($child)) {
                return true;
            }
        }

        return false;
    }

    private static function text(Node $node): string
    {
        $text = '';
        foreach ($node->getChildren() as $child) {
            $text .= match (true) {
                $child instanceof FootnoteRef => '',
                $child instanceof Text, $child instanceof Code, $child instanceof Math => $child->getContent(),
                $child instanceof SoftBreak, $child instanceof HardBreak => ' ',
                $child instanceof Symbol => ':' . $child->getName() . ':',
                $child instanceof Image => $child->getAlt(),
                default => self::text($child),
            };
        }

        return $text;
    }
}
