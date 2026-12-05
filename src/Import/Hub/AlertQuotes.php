<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;

/**
 * Marks each top-level quote whose source can be a GitHub alert, as the carve-js hub decides it: the first line is the
 * marker alone, not escaped and not ending in a hard break, and a later line has content (carve#7027). The HTML no
 * longer shows an escape or a hard break, so the hub converts only marked quotes.
 *
 * @internal
 */
final class AlertQuotes
{
    /**
     * @var string
     */
    public const MARK = 'data-carve-alert';

    /**
     * @var array<int, string>|null
     */
    private ?array $lines = null;

    public function __construct(private string $input)
    {
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        foreach ($event->getDocument()->children() as $node) {
            if ($node instanceof BlockQuote && $this->eligible($node->getStartLine(), $node->getEndLine())) {
                $node->data->set('attributes/' . self::MARK, '');
            }
        }
    }

    private function eligible(?int $start, ?int $end): bool
    {
        if ($start === null || $end === null) {
            return false;
        }
        $this->lines ??= preg_split('/\r\n|\r|\n/', $this->input) ?: [];
        $first = $this->lines[$start - 1] ?? '';
        if (
            preg_match('/\A {0,3}>[ \t]*\[!(?:NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]([ \t]*)\z/', $first, $m) !== 1
            || str_ends_with($m[1], '  ')
        ) {
            return false;
        }
        for ($i = $start; $i < $end; $i++) {
            if (trim(preg_replace('/\A[ \t]*>[ \t]?/', '', $this->lines[$i] ?? '') ?? '') !== '') {
                return true;
            }
        }

        return false;
    }
}
