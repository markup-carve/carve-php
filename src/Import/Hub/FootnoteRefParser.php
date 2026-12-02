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
     * @var array<string, true>|null
     */
    private ?array $cellLabels = null;

    private string $source = '';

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
        $this->source = $event->getMarkdown()->getContent();
        $this->cellLabels = null;
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('\[\^([^\s\]]++)(?:\]|(*SKIP)(*FAIL))');
    }

    public function parse(InlineParserContext $context): bool
    {
        [$label] = $context->getSubMatches();
        $labels = $this->labelsFor($context->getContainer());
        $definition = $labels[GfmNotes::fold($label)] ?? null;
        if ($context->getContainer() instanceof TableCell) {
            $definition = $this->cellDefinition($label, $labels, $definition);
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
     * The cell reached inline parsing with `\|` decoded. A definition spelled with `\|` matches as written
     * (carve#7255); one spelled with `|` only when it does not interrupt a paragraph (carve#7379).
     *
     * @param string $label
     * @param array<string, string> $labels
     * @param string|null $definition
     */
    private function cellDefinition(string $label, array $labels, ?string $definition): ?string
    {
        if ($definition !== null && $this->document !== null && str_contains($label, '|') && !str_contains($label, '\\|')) {
            $this->cellLabels ??= GfmTableNoteLabels::of($this->source);
            $definition = isset($this->cellLabels[GfmNotes::fold($label)]) ? $definition : null;
        }

        return $definition ?? $labels[GfmNotes::fold(str_replace('|', '\\|', $label))] ?? null;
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
