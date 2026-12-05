<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Node;

/**
 * A definition line inside a GFM paragraph interrupts it in the block reader. Rejoin the paragraph's text lines and
 * place the definitions that followed its first text line after it, as the carve-js bridge does.
 *
 * @internal
 */
final class GfmAbbreviationParagraphs
{
    public static function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $pending = [$event->getDocument()];
        while ($pending !== []) {
            $node = array_pop($pending);
            $run = [];
            $child = $node->firstChild();
            while ($child !== null) {
                $next = $child->next();
                if ($run !== [] && !self::adjacent($run[count($run) - 1], $child)) {
                    self::rejoin($run);
                    $run = [];
                }
                if ($child instanceof Paragraph || $child instanceof GfmAbbreviation) {
                    $run[] = $child;
                } else {
                    $pending[] = $child;
                }
                $child = $next;
            }
            self::rejoin($run);
        }
    }

    private static function adjacent(AbstractBlock $previous, Node $next): bool
    {
        return $next instanceof AbstractBlock && $previous->getEndLine() !== null
            && $previous->getEndLine() + 1 === $next->getStartLine();
    }

    /**
     * @param array<\League\CommonMark\Node\Block\AbstractBlock> $run
     */
    private static function rejoin(array $run): void
    {
        $first = null;
        $after = [];
        foreach ($run as $block) {
            if ($block instanceof GfmAbbreviation) {
                if ($first !== null) {
                    $after[] = $block;
                }

                continue;
            }
            if ($first === null) {
                $first = $block;

                continue;
            }
            $first->appendChild(new Newline(Newline::SOFTBREAK));
            foreach ($block->children() as $inline) {
                $first->appendChild($inline);
            }
            $block->detach();
        }
        if ($first === null) {
            return;
        }
        $anchor = $first;
        foreach ($after as $definition) {
            $anchor->insertAfter($definition);
            $anchor = $definition;
        }
    }
}
