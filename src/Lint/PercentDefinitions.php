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
     * The definitions, one on each line and each with a short destination, or null for more than the limit.
     */
    public ?string $source;

    public function __construct(Document $document, string $source)
    {
        $this->source = str_contains($source, '%%') && str_contains($source, '![') && str_contains($source, ']:')
            ? $this->collect($document, $source) : '';
    }

    private function collect(Document $document, string $source): ?string
    {
        $definitions = '';
        foreach ($document->children as $node) {
            $bounds = $node instanceof LinkReferenceDefinition && str_contains($node->key, '%%') ? Support::bounds($node) : null;
            if ($bounds === null) {
                continue;
            }
            $definition = substr($source, $bounds[0], $bounds[1] - $bounds[0]);
            // The rest of the definition may hold percent signs of its own.
            $definitions .= substr($definition, 0, (LabelEnds::nextClose($definition, 0) ?? 0) + 1) . ": u\n";
            if (strlen($definitions) > self::LONGEST) {
                return null;
            }
        }

        return $definitions;
    }
}
