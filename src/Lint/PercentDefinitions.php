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
            // C2-I-078: a key that starts with an at-sign forms no reference.
            if (!$node instanceof LinkReferenceDefinition || !str_contains($node->key, '%%') || $node->key[0] === '@') {
                continue;
            }
            // Longer keys are not copied. The rest of a definition may hold percent signs of its own, so only the key counts.
            if (strlen($node->key) > self::LONGEST) {
                return null;
            }
            $definition = $this->definition($node->key);
            if (strlen($definitions) + strlen($definition) > self::LONGEST) {
                return null;
            }
            $definitions .= $definition . "\n";
        }

        return $definitions;
    }

    /**
     * A definition of a key. A space keeps a caret from making another definition and a backslash from hiding the bracket.
     */
    private function definition(string $key): string
    {
        $start = $key[0] === '^' ? '[ ' : '[';

        return $start . $key . (Support::escaped($key, strlen($key)) ? ' ]: /' : ']: /');
    }
}
