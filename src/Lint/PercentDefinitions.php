<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;

/**
 * C2-I-074: the link definitions whose key holds percent signs. Only they decide whether a comment starts in a shortcut
 * image.
 *
 * @internal
 */
final readonly class PercentDefinitions
{
    /**
     * The definitions that are parsed with a content take at most so many bytes, since each content parses them again.
     *
     * @var int
     */
    private const LONGEST = 256;

    /**
     * The definitions, one on each line and each with its key and a short destination, or null for more than the limit.
     */
    public ?string $source;

    public function __construct(Document $document, string $source)
    {
        $this->source = str_contains($source, '%%') && str_contains($source, '![') && str_contains($source, ']:')
            ? $this->collect($document) : '';
    }

    private function collect(Document $document): ?string
    {
        $definitions = '';
        foreach ($document->children as $node) {
            if (!$node instanceof LinkReferenceDefinition || !str_contains($node->key, '%%')) {
                continue;
            }
            if (strlen($definitions) + strlen($node->key) > self::LONGEST) {
                return null;
            }
            // The rest of the definition may hold percent signs of its own. A letter would be one less for the comment.
            // The spaces keep a caret or an at-sign from making another definition and a backslash from hiding the bracket.
            $definitions .= (in_array($node->key[0], ['^', '@'], true) ? '[ ' : '[') . $node->key . " ]: /\n";
        }

        return $definitions;
    }
}
