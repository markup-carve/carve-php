<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;

/**
 * The 0.1 importer carried quote marks past the block depth cap as text with each mark spaced from the next, as the
 * native reader writes them (`>>> x` becomes `> > > x`).
 *
 * @internal
 */
final class CappedQuoteChains
{
    /**
     * @var string
     */
    private const CHAIN = '/\A(?:>|[ \t]|(?:[-*+]|\d{1,9}[.)])(?=[ \t]))+/';

    /**
     * @var array<array{string, string}>
     */
    private array $chains = [];

    /**
     * Note the line that starts with a capped quote mark.
     */
    public function record(string $remainder): void
    {
        if (preg_match(self::CHAIN, $remainder, $match) !== 1 || !str_contains($match[0], '>>')) {
            return;
        }
        $raw = rtrim($match[0], " \t");
        $this->chains[] = [$raw, (string)preg_replace('/>(?=>)/', '> ', $raw)];
    }

    public function apply(DocumentParsedEvent $event): void
    {
        if ($this->chains === []) {
            return;
        }
        foreach ($event->getDocument()->iterator() as $node) {
            if ($this->chains === []) {
                return;
            }
            if (!$node instanceof Text || !$node->parent() instanceof Paragraph) {
                continue;
            }
            $previous = $node->previous();
            if ($previous !== null && !$previous instanceof Newline) {
                continue;
            }
            [$raw, $spaced] = $this->chains[0];
            if (str_starts_with($node->getLiteral(), $raw)) {
                $node->setLiteral($spaced . substr($node->getLiteral(), strlen($raw)));
                array_shift($this->chains);
            }
        }
    }
}
