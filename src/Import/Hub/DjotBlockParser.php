<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use WeakMap;

/**
 * The library block parser with the djot.js autolinks of `DjotInlineParser` and the djot.js list markers of
 * `DjotListParser`.
 */
final class DjotBlockParser extends BlockParser
{
    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> The reference label of each reference link and image.
     */
    private WeakMap $labels;

    public function __construct()
    {
        parent::__construct();
        $this->inlineParser = new DjotInlineParser($this);
        // The library's own test for a line that ends a list instead of continuing its paragraph.
        $opensBlock = Closure::bind(fn (string $line): bool => $this->opensBlock($line), $this, BlockParser::class);
        $this->listParser = new DjotListParser($opensBlock);
        $this->labels = new WeakMap();
    }

    public function deferReference(Link $node, string $label, int $line, int $column): void
    {
        parent::deferReference($node, $label, $line, $column);
        $this->labels[$node] = $label;
    }

    public function transferDeferredReference(Link $link, Image $image): void
    {
        parent::transferDeferredReference($link, $image);
        if (isset($this->labels[$link])) {
            $this->labels[$image] = $this->labels[$link];
        }
    }

    /**
     * Whether the image names a reference the document does not define; djot.js renders it as `<img>` without `alt`
     * and `src`.
     */
    public function hasUndefinedReference(Image $image): bool
    {
        return isset($this->labels[$image]) && $this->getReference($this->labels[$image]) === null;
    }

    /**
     * Djot treats a tab after the caption marker as its separating space. The library's caption parser only accepts
     * a literal space, so hand it the equivalent marker line while preserving its usual host and inline handling.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseCaption(Node $parent, array $lines, int $start): ?int
    {
        if (preg_match('/^\^\t/', $lines[$start]) === 1) {
            $lines[$start] = '^ ' . substr($lines[$start], 2);
        }

        return parent::tryParseCaption($parent, $lines, $start);
    }
}
