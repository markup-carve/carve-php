<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Extension\CommonMark\Parser\Inline\OpenBracketParser;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Reference\Reference;
use WeakMap;

/**
 * A footnote reference only where its definition exists, as in cmark-gfm. Otherwise the bracket opens as usual, so
 * escapes in the label still apply; the library wrote an orphan's source back as text (carve-php#6246).
 */
final class FootnoteRefParser implements InlineParserInterface
{
    private OpenBracketParser $bracket;

    /**
     * @var \WeakMap<\League\CommonMark\Node\Block\Document, array<string, true>>
     */
    private WeakMap $labels;

    /**
     * A table cell is parsed before it joins the tree, so its root is not the document.
     */
    private ?Document $document = null;

    public function __construct()
    {
        $this->bracket = new OpenBracketParser();
        $this->labels = new WeakMap();
    }

    public function onDocumentPreParsed(DocumentPreParsedEvent $event): void
    {
        $this->document = $event->getDocument();
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('\[\^([^\s\]]++)(?:\]|(*SKIP)(*FAIL))');
    }

    public function parse(InlineParserContext $context): bool
    {
        [$label] = $context->getSubMatches();
        if (!isset($this->definitions($context->getContainer())[$label])) {
            // A link definition the library read for the label keeps the library's reading.
            return !$context->getReferenceMap()->contains('^' . $label) && $this->bracket->parse($context);
        }
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $context->getContainer()->appendChild(new FootnoteRef(new Reference($label, '#fn:' . $label, $label)));

        return true;
    }

    /**
     * @return array<string, true>
     */
    private function definitions(Node $node): array
    {
        while ($node->parent() !== null) {
            $node = $node->parent();
        }
        if (!$node instanceof Document) {
            if ($this->document === null) {
                return [];
            }
            $node = $this->document;
        }
        if (!isset($this->labels[$node])) {
            $labels = [];
            $walker = $node->walker();
            while (($event = $walker->next()) !== null) {
                $found = $event->getNode();
                if ($event->isEntering() && $found instanceof Footnote) {
                    $labels[$found->getReference()->getLabel()] = true;
                }
            }
            $this->labels[$node] = $labels;
        }

        return $this->labels[$node];
    }
}
