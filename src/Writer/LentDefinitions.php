<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;

/**
 * The link definitions of a tree. A source that the writer copies out of it is read with those that it names.
 *
 * @internal
 */
final readonly class LentDefinitions
{
    /**
     * @var array<string, string> The target of each definition by its key.
     */
    public array $targets;

    public function __construct(Document $tree)
    {
        $targets = [];
        foreach ($tree->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $targets[$child->key] = $child->href;
            }
        }
        $this->targets = $targets;
    }

    /**
     * What `$source` reads as, with the definitions behind it.
     */
    public function read(string $source, bool $positions = false): Document
    {
        $definitions = '';
        foreach ($this->named($source) as $name => $target) {
            $definitions .= "\n\n[" . $name . ']: ' . $target;
        }

        return (new ReadbackParse())->tree($source . $definitions, $positions);
    }

    /**
     * @return array<string, string> The targets of the definitions that `$source` names.
     */
    public function named(string $source): array
    {
        preg_match_all('/\[([^\[\]^][^\[\]]*)\]/', $source, $names);
        $named = [];
        foreach (array_unique($names[1]) as $name) {
            if (isset($this->targets[$name])) {
                $named[$name] = $this->targets[$name];
            }
        }

        return $named;
    }
}
