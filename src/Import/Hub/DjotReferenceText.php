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
     * @var \WeakMap<\Djot\Node\Block\Heading, string>
     */
    private WeakMap $headings;

    public function __construct()
    {
        $this->texts = new WeakMap();
        $this->headings = new WeakMap();
    }

    public function set(Node $node, string $text): void
    {
        $this->texts[$node] = $text;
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
                $imageAlt && $child instanceof Image => $child->getAlt(),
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
