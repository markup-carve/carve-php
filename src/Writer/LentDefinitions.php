<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;

/**
 * The link and abbreviation definitions of a tree. A source that the writer copies out of it is read with those that it names.
 *
 * @internal
 */
final readonly class LentDefinitions
{
    /**
     * @var string
     */
    private const WORD = '/[\p{L}\p{N}]++/u';

    /**
     * @var array<array<string>> The expansion of each abbreviation by the first word of its key and by the key.
     */
    private array $abbreviations;

    /**
     * @var array<string, string> The target of each definition by its key.
     */
    public array $targets;

    public function __construct(Document $tree)
    {
        $targets = [];
        $abbreviations = [];
        foreach ($tree->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $targets[$child->key] = $child->href;
            } elseif ($child instanceof AbbreviationDef && preg_match(self::WORD, $child->key, $word) === 1) {
                $abbreviations[$word[0]][$child->key] = $child->expansion;
            }
        }
        $this->targets = $targets;
        $this->abbreviations = $abbreviations;
    }

    /**
     * What `$source` reads as, with the definitions behind it.
     */
    public function read(string $source): Document
    {
        return (new ReadbackParse())->tree($source . $this->links($source) . $this->abbreviations($source));
    }

    /**
     * The spelling of the link definitions that `$source` names.
     */
    public function links(string $source): string
    {
        $definitions = '';
        foreach ($this->named($source) as $name => $target) {
            $definitions .= "\n\n[" . $name . ']: ' . $target;
        }

        return $definitions;
    }

    private function abbreviations(string $source): string
    {
        if ($this->abbreviations === []) {
            return '';
        }
        preg_match_all(self::WORD, $source, $words);
        $definitions = '';
        foreach (array_intersect_key($this->abbreviations, array_flip($words[0])) as $named) {
            foreach ($named as $key => $expansion) {
                $definitions .= str_contains($source, (string)$key) ? "\n\n*[" . $key . ']: ' . $expansion : '';
            }
        }

        return $definitions;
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
