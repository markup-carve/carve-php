<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\Heading;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Node;
use Djot\Renderer\HeadingIdTracker;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * The library labels a heading by its rendered text, djot.js by its string content.
 *
 * @internal
 */
final class DjotHeadingIdTracker extends HeadingIdTracker
{
    /**
     * @param \MarkupCarve\Carve\Import\Hub\DjotInlineParser $inlineParser
     * @param \Closure(string): string|null $idTransformer
     * @param string|null $sentinel The character `DjotHtml` stands in for an authored U+FFFD.
     */
    public function __construct(
        private readonly DjotInlineParser $inlineParser,
        ?Closure $idTransformer = null,
        private readonly ?string $sentinel = null,
    ) {
        parent::__construct($idTransformer);
    }

    public function getPlainText(Node $node): string
    {
        return $node instanceof Heading ? $this->inlineParser->headingKey($node) : parent::getPlainText($node);
    }

    public function reserveExplicitIds(Node $node): void
    {
        $id = $this->effectiveId($node);
        if ($id !== null) {
            $this->trackId($id);
        }
        foreach ($node->getChildren() as $child) {
            $this->reserveExplicitIds($child);
        }
    }

    protected function generateId(Heading $node): string
    {
        $id = $this->effectiveId($node);
        if ($id !== null) {
            $this->trackId($id);

            return $id;
        }
        if ($node->getFoldedAttribute('id') !== null) {
            // The first authored id was empty. The library would read a later case variant as an explicit id.
            $withoutId = clone $node;
            foreach (array_keys($node->getAttributes()) as $name) {
                if (strcasecmp($name, 'id') === 0) {
                    $withoutId->removeAttribute($name);
                }
            }

            $node = $withoutId;
        }

        // djot.js starts an otherwise empty heading identifier at `s`.
        if ($this->normalizeId($this->extractPlainText($node, forId: true)) === '') {
            $this->getPlainText($node);
            do {
                $this->sectionCounter++;
                $fallback = $this->sectionCounter === 1 ? 's' : 's-' . $this->sectionCounter;
            } while (isset($this->usedIds[$fallback]));
            $this->usedIds[$fallback] = 0;

            return $fallback;
        }

        return parent::generateId($node);
    }

    public function trackId(string $id): void
    {
        parent::trackId($this->native($id));
    }

    /**
     * The slug Carve gives the heading.
     */
    public function normalizeId(string $text): string
    {
        $text = $this->native($text);
        $slug = Slug::of($text, HeadingIds::KeepCase);

        return $slug === 's' && preg_match('/[0-9A-Za-z\x80-\xFF]/', str_replace(Tables::SLUG_REMOVED, '', $text)) !== 1 ? '' : $slug;
    }

    private function native(string $text): string
    {
        return $this->sentinel === null ? $text : str_replace($this->sentinel, "\u{FFFD}", $text);
    }

    private function effectiveId(Node $node): ?string
    {
        foreach ($node->getAttributes() as $name => $value) {
            if (strtolower($name) === 'id') {
                return $value === '' ? null : $value;
            }
        }

        return null;
    }

    /**
     * The library leaves escaped characters out of an id, so a reference would miss its heading.
     */
    protected function extractPlainText(Node $node, bool $forId = false): string
    {
        return $node instanceof EscapedText ? $node->getContent() : parent::extractPlainText($node, $forId);
    }

    /**
     * Carve numbers the second heading of an id `-2`, the library `-1`.
     */
    protected function dedupe(string $baseId): string
    {
        $this->usedIds[$baseId] = isset($this->usedIds[$baseId]) ? max(1, $this->usedIds[$baseId]) : 0;

        return $this->usedIds[$baseId] === 0 ? $baseId : parent::dedupe($baseId);
    }
}
