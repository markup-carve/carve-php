<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\Heading;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Node;
use Djot\Renderer\HeadingIdTracker;

/**
 * The library labels a heading by its rendered text, djot.js by its string content.
 *
 * @internal
 */
final class DjotHeadingIdTracker extends HeadingIdTracker
{
    public function __construct(private readonly DjotInlineParser $inlineParser, ?Closure $idTransformer = null)
    {
        parent::__construct($idTransformer);
    }

    public function getPlainText(Node $node): string
    {
        return $node instanceof Heading ? $this->inlineParser->headingKey($node) : parent::getPlainText($node);
    }

    public function reserveExplicitIds(Node $node): void
    {
        $id = self::effectiveId($node);
        if ($id !== null) {
            $this->trackId($id);
        }
        foreach ($node->getChildren() as $child) {
            $this->reserveExplicitIds($child);
        }
    }

    protected function generateId(Heading $node): string
    {
        $id = self::effectiveId($node);
        if ($id !== null) {
            $this->trackId($id);

            return $id;
        }

        return parent::generateId($node);
    }

    private static function effectiveId(Node $node): ?string
    {
        $id = null;
        foreach ($node->getAttributes() as $name => $value) {
            if (strtolower($name) === 'id') {
                $id ??= $value;
                if ($value === '') {
                    return '';
                }
            }
        }

        return $id;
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
