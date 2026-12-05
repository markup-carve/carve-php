<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Extension\CommonMark\Parser\Inline\OpenBracketParser;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Extension\Table\TableCell;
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
 *
 * @internal
 */
final class FootnoteRefParser implements InlineParserInterface
{
    private OpenBracketParser $bracket;

    /**
     * The first definition label as written, by folded label.
     *
     * @var \WeakMap<\League\CommonMark\Node\Block\Document, array<string, string>>
     */
    private WeakMap $labels;

    /**
     * A table cell is parsed before it joins the tree, so its root is not the document.
     */
    private ?Document $document = null;

    /**
     * @param array<string, string> $externalLabels Folded labels of definitions in the containing document.
     */
    public function __construct(private readonly array $externalLabels = [])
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
        return InlineParserMatch::regex('\[\^([^ \t\r\n\]]++)(?:\]|(*SKIP)(*FAIL))');
    }

    public function parse(InlineParserContext $context): bool
    {
        [$label] = $context->getSubMatches();
        $labels = $this->labelsFor($context->getContainer());
        $definition = $labels[GfmNotes::fold($label)] ?? null;
        if ($definition === null && $context->getContainer() instanceof TableCell) {
            // The cell reached inline parsing with `\|` decoded; a definition may spell the pipe escaped (carve#7255).
            $definition = $labels[GfmNotes::fold(str_replace('|', '\\|', $label))] ?? null;
        }
        if ($definition === null) {
            // A link definition the library read for the label keeps the library's reading.
            return !$context->getReferenceMap()->contains('^' . $label) && $this->bracket->parse($context);
        }
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $reference = new FootnoteRef(new Reference($definition, '#fn:' . $definition, $definition));
        if ($context->getContainer() instanceof TableCell) {
            $reference->data->set('cellLabel', $label);
        }
        $context->getContainer()->appendChild($reference);

        return true;
    }

    /**
     * @return array<string, string>
     */
    public function labelsFor(Node $node): array
    {
        while ($node->parent() !== null) {
            $node = $node->parent();
        }
        if (!$node instanceof Document) {
            if ($this->document === null) {
                return $this->externalLabels;
            }
            $node = $this->document;
        }
        if (!isset($this->labels[$node])) {
            $labels = $this->externalLabels;
            $walker = $node->walker();
            while (($event = $walker->next()) !== null) {
                $found = $event->getNode();
                if ($event->isEntering() && $found instanceof Footnote) {
                    $label = $found->getReference()->getLabel();
                    $labels[GfmNotes::fold($label)] ??= $label;
                }
            }
            $this->labels[$node] = $labels;
        }

        return $this->labels[$node];
    }
}
