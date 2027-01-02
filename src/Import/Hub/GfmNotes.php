<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Extension\Footnote\Node\FootnoteContainer;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Inline\Text;
use MarkupCarve\Carve\Resolve\UnicodeCase;

/**
 * carve#7142: the note section holds the first definition of every label in source order, as 0.1 imported it; the
 * library's listeners drop unused definitions and order the rest by first call. A call to an undefined label is text.
 *
 * @internal
 */
final class GfmNotes
{
    /**
     * @param array<string, string> $externalLabels Folded labels of definitions in the containing document.
     */
    public function __construct(private readonly array $externalLabels = [])
    {
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $document = $event->getDocument();
        $definitions = [];
        $duplicates = [];
        $refs = [];
        $items = [];
        foreach ($document->iterator() as $node) {
            if ($node instanceof FootnoteRef) {
                $refs[] = $node;
            } elseif ($node instanceof Footnote) {
                $parent = $node->parent();
                if ($parent instanceof ListItem) {
                    $items[spl_object_id($parent)] = $parent;
                }
                $label = self::fold($node->getReference()->getLabel());
                if (isset($definitions[$label])) {
                    $duplicates[] = $node;
                } else {
                    $definitions[$label] = $node;
                }
            }
        }
        foreach ($refs as $ref) {
            $label = $ref->getReference()->getLabel();
            if (!isset($definitions[self::fold($label)]) && !isset($this->externalLabels[self::fold($label)])) {
                $ref->replaceWith(new Text('[^' . $label . ']'));
            }
        }
        array_map(NoteParagraphs::separate(...), $items);
        foreach ($duplicates as $duplicate) {
            $duplicate->detach();
        }
        if ($definitions === []) {
            return;
        }
        $container = new FootnoteContainer();
        $document->appendChild($container);
        foreach ($definitions as $definition) {
            $container->appendChild($definition);
        }
    }

    /**
     * GFM matches note labels as micromark normalizes them: whitespace collapsed, case folded (`ẞ`, `ß`, `ss` alike).
     */
    public static function fold(string $label): string
    {
        $collapsed = trim((string)preg_replace('/[\t\n\r ]+/', ' ', $label), ' ');

        return (new UnicodeCase())->key($collapsed);
    }
}
