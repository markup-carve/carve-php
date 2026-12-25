<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Heading;
use Djot\Node\ContentNodeInterface;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Node;
use WeakMap;

/**
 * The text djot.js (`getStringContent`) matches a heading or a collapsed reference by (carve-php#6593): smart
 * punctuation counts as its source, and a quote pair as nothing. The library keeps only the typographic characters.
 *
 * @internal
 */
final class DjotReferenceText
{
    /**
     * @var \WeakMap<\Djot\Node\Node, string> The text of each quote, smart character and image.
     */
    private WeakMap $texts;

    /**
     * @var \WeakMap<\Djot\Node\Node, string> The alternative text of each image whose outer image is still open.
     */
    private WeakMap $innerAlts;

    /**
     * @var \WeakMap<\Djot\Node\Block\Heading, string>
     */
    private WeakMap $headings;

    public function __construct()
    {
        $this->texts = new WeakMap();
        $this->innerAlts = new WeakMap();
        $this->headings = new WeakMap();
    }

    public function set(Node $node, string $text): void
    {
        $this->texts[$node] = $text;
    }

    /**
     * The texts of an image inside an image, which only the outer one reads.
     */
    public function setInner(Image $image, string $text, string $alt): void
    {
        $this->texts[$image] = $text;
        $this->innerAlts[$image] = $alt;
    }

    /**
     * Drops the texts of the images in a closed label: nested labels would hold the same text once a level.
     */
    public function releaseImages(Node $label): void
    {
        foreach ($label->getChildren() as $child) {
            if ($child instanceof Image) {
                unset($this->texts[$child], $this->innerAlts[$child]);
            }
            $this->releaseImages($child);
        }
    }

    public function keep(Heading $heading): void
    {
        $this->headings[$heading] ??= $this->of($heading);
    }

    public function kept(Heading $heading): string
    {
        return $this->headings[$heading] ?? $this->of($heading);
    }

    /**
     * @param \Djot\Node\Node $node
     * @param bool $imageAlt Image alternative text omits footnote references.
     */
    public function of(Node $node, bool $imageAlt = false): string
    {
        $text = '';
        foreach ($node->getChildren() as $child) {
            $text .= match (true) {
                $imageAlt && $child instanceof Image => $this->innerAlts[$child] ?? $child->getAlt(),
                isset($this->texts[$child]) => $this->texts[$child],
                $child instanceof ContentNodeInterface => $child->getContent(),
                $child instanceof FootnoteRef => $imageAlt ? self::noteAlt($child->getLabel()) : $child->getLabel(),
                $child instanceof SoftBreak, $child instanceof HardBreak => "\n",
                default => $this->of($child, $imageAlt),
            };
        }

        return $text;
    }

    /**
     * A note label with an escape stays visible in the alternative text.
     */
    private static function noteAlt(string $label): string
    {
        return preg_match('/\\\\(?:[!-\/:-@\[-`{-~]|\z)/', $label) === 1 ? $label : '';
    }
}
