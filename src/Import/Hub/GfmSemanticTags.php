<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Node\Block\Paragraph;
use SplObjectStorage;

/**
 * carve#7098: a known inline tag of GFM that pairs with its closer in the same paragraph, heading or table cell is
 * HTML the importer maps (C2-M-044), as the 0.1 importer read it; any other inline HTML stays raw.
 *
 * @internal
 */
final class GfmSemanticTags
{
    /**
     * @var string
     */
    private const TAG = '/^<(\/?)(b|del|em|i|ins|mark|s|strike|strong|sub|sup|u)(?:\s[^<>]*)?\s*>$/i';

    /**
     * @var \SplObjectStorage<\League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline, true>
     */
    private SplObjectStorage $paired;

    public function __construct()
    {
        $this->paired = new SplObjectStorage();
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $open = [];
        $walker = $event->getDocument()->walker();
        while ($step = $walker->next()) {
            $node = $step->getNode();
            if ($node instanceof Paragraph || $node instanceof Heading || $node instanceof TableCell) {
                $open = [];

                continue;
            }
            if (!$step->isEntering() || !$node instanceof HtmlInline || preg_match(self::TAG, $node->getLiteral(), $tag) !== 1) {
                continue;
            }
            $name = strtolower($tag[2]);
            if ($tag[1] === '') {
                $open[] = [$name, $node];

                continue;
            }
            $last = array_pop($open);
            if ($last === null || $last[0] !== $name) {
                $open = [];

                continue;
            }
            $this->paired[$last[1]] = true;
            $this->paired[$node] = true;
        }
    }

    public function holds(HtmlInline $node): bool
    {
        return isset($this->paired[$node]);
    }
}
