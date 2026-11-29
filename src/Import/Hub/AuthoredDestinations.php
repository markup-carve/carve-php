<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Node\NodeIterator;

/**
 * CommonMark percent-encodes destination characters before rendering HTML. Recover the authored spelling only when
 * the source actually contains it; an authored percent escape stays an escape.
 */
final class AuthoredDestinations
{
    private int $nextOffset = 0;

    private ?string $unescapedSource = null;

    /**
     * @var array<string, string>
     */
    private array $referenceDestinations = [];

    public function __construct(private string $source)
    {
    }

    public function restore(DocumentParsedEvent $event): void
    {
        foreach (new NodeIterator($event->getDocument()) as $node) {
            if (!$node instanceof AbstractWebResource || $node->data->get('carve-bare-url', false)) {
                continue;
            }
            $url = $node->getUrl();
            if (!str_contains($url, '%')) {
                continue;
            }
            $reference = $node->data->has('reference');
            $authored = $reference && isset($this->referenceDestinations[$url])
                ? $this->referenceDestinations[$url]
                : $this->find($url);
            if ($authored !== null) {
                $node->setUrl($authored);
                if ($reference) {
                    $this->referenceDestinations[$url] = $authored;
                }
            }
        }
    }

    private function find(string $url): ?string
    {
        $decoded = rawurldecode($url);
        $literalAt = strpos($this->source, $decoded, $this->nextOffset);
        $beforeLiteral = $literalAt === false ? null : substr($this->source, $this->nextOffset, $literalAt - $this->nextOffset);
        $escapedAt = $beforeLiteral === null ? strpos($this->source, $url, $this->nextOffset) : strpos($beforeLiteral, $url);
        if ($literalAt !== false && $escapedAt === false) {
            $this->nextOffset = $literalAt + strlen($decoded);

            return $decoded;
        }
        if ($escapedAt !== false) {
            $this->nextOffset = ($beforeLiteral === null ? 0 : $this->nextOffset) + $escapedAt + strlen($url);

            return $url;
        }
        $segments = preg_split('/(%[0-9A-Fa-f]{2})/', $url, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($segments === false) {
            return null;
        }
        $pattern = '';
        foreach ($segments as $segment) {
            if (preg_match('/^%([0-9A-Fa-f]{2})$/D', $segment, $match) === 1) {
                $decoded = pack('H*', $match[1]);
                $pattern .= '(?:' . preg_quote($segment, '/') . '|' . preg_quote($decoded, '/') . ')';
            } else {
                $pattern .= preg_quote($segment, '/');
            }
        }
        $this->unescapedSource ??= preg_replace('/\\\\([[:punct:]])/', '$1', $this->source) ?? $this->source;
        foreach ([$this->unescapedSource, $this->source] as $haystack) {
            if (preg_match('/' . $pattern . '/', $haystack, $match, PREG_OFFSET_CAPTURE, $this->nextOffset) === 1) {
                $this->nextOffset = $match[0][1] + strlen($match[0][0]);

                return mb_check_encoding($match[0][0], 'UTF-8') ? $match[0][0] : null;
            }
        }

        return null;
    }
}
