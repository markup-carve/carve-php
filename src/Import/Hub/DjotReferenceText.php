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
use Djot\Parser\BlockParser;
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
     * @var array<string, string>
     */
    private const SOURCES = ["\u{2013}" => '--', "\u{2014}" => '---', "\u{2026}" => '...'];

    /**
     * @var array<string, string> What stands for an authored character while its text is read again.
     */
    private const STAND_INS = ["\u{2013}" => "\x0E", "\u{2014}" => "\x0F", "\u{2026}" => "\x10"];

    /**
     * @var \WeakMap<\Djot\Node\Node, string> The text of each quote and image.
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

    public function keep(Heading $heading, string $source): void
    {
        $this->headings[$heading] ??= $this->of($heading, $source);
    }

    public function kept(Heading $heading): string
    {
        return $this->headings[$heading] ?? self::content($heading, [], $this->texts);
    }

    /**
     * @param \Djot\Node\Node $node
     * @param string $source
     * @param bool $exact Whether a text with both `--` or `...` and the characters they become is read again; not
     *   for each label around another.
     * @param bool $imageAlt Whether footnote references are omitted from image alternative text.
     */
    public function of(Node $node, string $source, bool $exact = true, bool $imageAlt = false): string
    {
        $generated = str_contains($source, '--') || str_contains($source, '...');
        if ($exact && $generated && strtr($source, self::STAND_INS) !== $source) {
            $copy = new Heading(1);
            $parser = new DjotInlineParser(new BlockParser());
            $parser->parse($copy, strtr($source, self::STAND_INS));

            return strtr($imageAlt ? $parser->imageAltKey($copy) : $parser->headingKey($copy), array_flip(self::STAND_INS));
        }

        return self::content($node, $generated ? self::SOURCES : [], $this->texts, $imageAlt);
    }

    /**
     * @param \Djot\Node\Node $node
     * @param array<string, string> $sources
     * @param \WeakMap<\Djot\Node\Node, string> $texts
     * @param bool $imageAlt
     */
    private static function content(Node $node, array $sources, WeakMap $texts, bool $imageAlt = false): string
    {
        $text = '';
        foreach ($node->getChildren() as $child) {
            if ($imageAlt && $child instanceof Image) {
                $text .= $child->getAlt();

                continue;
            }
            $text .= $texts[$child] ?? match (true) {
                $child instanceof ContentNodeInterface => strtr($child->getContent(), $sources),
                $child instanceof FootnoteRef => !$imageAlt || str_contains($child->getLabel(), '\\') ? $child->getLabel() : '',
                $child instanceof SoftBreak, $child instanceof HardBreak => "\n",
                default => self::content($child, $sources, $texts, $imageAlt),
            };
        }

        return $text;
    }
}
