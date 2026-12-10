<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Node;
use WeakMap;
use function is_array;

/**
 * The plus forms a parse recorded on a document: on a node tree in its layout, on a readonly document beside it.
 *
 * @internal
 */
final class PlusEventStore
{
    /**
     * The plus forms of each readonly document a typed parse made.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, array<\MarkupCarve\Carve\Block\PlusEvent>>|null
     */
    private static ?WeakMap $typed = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param array<\MarkupCarve\Carve\Block\PlusEvent> $events
     */
    public function remember(Document $doc, array $events): void
    {
        if ($events === [] && self::$typed === null) {
            return;
        }
        self::$typed ??= new WeakMap();
        if ($events === []) {
            unset(self::$typed[$doc]);

            return;
        }
        self::$typed[$doc] = $events;
    }

    /**
     * @param \MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\Generated\Document $doc
     *
     * @return array<\MarkupCarve\Carve\Block\PlusEvent>
     */
    public function of(Node|Document $doc): array
    {
        if ($doc instanceof Document) {
            return self::$typed !== null && isset(self::$typed[$doc]) ? array_values(self::$typed[$doc]) : [];
        }
        $events = $doc->layout['plus'] ?? null;
        if (!is_array($events)) {
            return [];
        }
        $out = [];
        foreach ($events as $event) {
            if ($event instanceof PlusEvent) {
                $out[] = $event;
            }
        }

        return $out;
    }
}
