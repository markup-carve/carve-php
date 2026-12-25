<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Reference\ReferenceMap;
use League\CommonMark\Reference\ReferenceMapInterface;
use MarkupCarve\Carve\Inline\Chars;

/**
 * The document's link definitions, for the references in an abbreviation expansion (carve#7138). As 0.1 wrote them, an
 * image reference is full and a link reference full or collapsed.
 *
 * @internal
 */
final class GfmExpansionReferences
{
    /**
     * @var string
     */
    private const LABEL = '/\[((?:\\\\.|[^\\\\\[\]])*+)\]/s';

    private ReferenceMapInterface $document;

    public function __construct()
    {
        $this->document = new ReferenceMap();
    }

    public function register(Environment $environment): void
    {
        $environment->addInlineParser(new InlineLinkParser(false, true, null, null, null), 100);
        $environment->addEventListener(DocumentPreParsedEvent::class, function (DocumentPreParsedEvent $event): void {
            foreach ($this->document as $reference) {
                $event->getDocument()->getReferenceMap()->add($reference);
            }
        });
        $environment->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event): void {
            GfmReferences::markNested($event);
            $this->spellForms($event);
        });
    }

    /**
     * Keeps the definitions the expansion names; whether there is one.
     */
    public function select(string $expansion, ?ReferenceMapInterface $document): bool
    {
        $this->document = new ReferenceMap();
        if ($document === null || preg_match_all(self::LABEL, $expansion, $labels) === 0) {
            return false;
        }
        foreach ($labels[1] as $label) {
            $reference = (new DotlessLabels())->find($document, $label);
            if ($reference !== null) {
                $this->document->add($reference);
            }
        }

        return count($this->document) > 0;
    }

    private function spellForms(DocumentParsedEvent $event): void
    {
        foreach ($event->getDocument()->iterator() as $node) {
            $key = $node instanceof Link || $node instanceof Image ? $node->data->get('attributes/data-carve-ref', null) : null;
            if (!is_string($key)) {
                continue;
            }
            $collapsed = $node instanceof Link && $node->data->get(GfmReferences::FORM, 'full') !== 'full'
                && $this->spells($node, $key);
            $node->data->remove('attributes/data-carve-ref-shortcut');
            $node->data->remove('attributes/data-carve-ref-collapsed');
            if ($collapsed) {
                $node->data->set('attributes/data-carve-ref-collapsed', '');
            }
        }
    }

    private function spells(Link $link, string $key): bool
    {
        $only = $link->firstChild();

        return $only instanceof Text && $only === $link->lastChild()
            && Chars::fold($only->getLiteral()) === GfmReferences::plainKey($key);
    }
}
