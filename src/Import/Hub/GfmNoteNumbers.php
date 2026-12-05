<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Reference\Reference;

/**
 * Numbers the notes by first call. The library's listener counts repeated calls in the label itself (`a__2`), which
 * a label may also spell.
 *
 * @internal
 */
final class GfmNoteNumbers
{
    public static function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $notes = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if (!$node instanceof FootnoteRef) {
                continue;
            }
            $reference = $node->getReference();
            $destination = $reference->getDestination();
            $notes[$destination] ??= ['number' => count($notes) + 1, 'calls' => 0];
            $node->data->set('call', ++$notes[$destination]['calls']);
            $node->setReference(new Reference($reference->getLabel(), $destination, (string)$notes[$destination]['number']));
        }
    }
}
