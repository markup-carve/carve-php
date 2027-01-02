<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;

/**
 * The link reference definitions that a link or an image uses, in a document with included files: each file can define
 * one key, so a definition counts by its node and not by its key (C2-N-054).
 *
 * @internal
 */
final class TypedUsedDefinitions
{
    /**
     * The first definition of each key, by the object id of its file.
     *
     * @var array<int, array<string, \MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition>>
     */
    private array $files = [];

    /**
     * The file around each file, by object id.
     *
     * @var array<int, int>
     */
    private array $outer = [];

    /**
     * The first definition of the same key and file for each one, by object id.
     *
     * @var array<int, int>
     */
    private array $first = [];

    /**
     * @var array<int, true>
     */
    private array $used = [];

    public function __construct(Document $doc, private readonly TypedNoteLabels $notes, ?TypedCopyFiles $copyFiles)
    {
        $references = [];
        $this->file($doc);
        /** @var array<array{0: \MarkupCarve\Carve\Ast\Node, 1: int}> $pending */
        $pending = [[$doc, spl_object_id($doc)]];
        while ($pending !== []) {
            [$node, $file] = array_pop($pending);
            if ($node instanceof IncludeNode && $node->children !== null) {
                $this->file($node);
                $this->outer[spl_object_id($node)] = $file;
                $file = spl_object_id($node);
            } elseif (($node instanceof Link && $node->href !== null) || ($node instanceof Image && $node->src !== null)) {
                if ($node->key !== null) {
                    $origin = $copyFiles?->fileOf($node);
                    $references[] = [
                        $node->key, $file, match (true) {
                        $origin === null => $file,
                        // The expansion replaced the document that a copy names.
                        $origin instanceof Document => spl_object_id($doc),
                        default => spl_object_id($origin),
                        },
                    ];
                }
            }
            foreach ($this->below($node) as $child) {
                $pending[] = [$child, $file];
            }
        }
        foreach ($references as [$key, $file, $origin]) {
            $this->reference($key, isset($this->files[$origin]) ? $origin : $file);
        }
    }

    public function has(LinkReferenceDefinition $definition): bool
    {
        $id = spl_object_id($definition);

        return isset($this->used[$this->first[$id] ?? $id]);
    }

    /**
     * The content of an extension is what the export writes of it.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function below(Node $node): array
    {
        $children = $node instanceof SnippetDefinition ? $node->children : $this->notes->written($node);

        return array_values(array_filter($children, static fn (object $child): bool => $child instanceof Node));
    }

    private function file(Document|IncludeNode $file): void
    {
        $keys = [];
        foreach ($file->children ?? [] as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $keys[$child->key] ??= $child;
                $this->first[spl_object_id($child)] = spl_object_id($keys[$child->key]);
            }
        }
        $this->files[spl_object_id($file)] = $keys;
    }

    /**
     * A reference that finds no definition leads to a heading.
     */
    private function reference(string $key, ?int $file): void
    {
        for (; $file !== null; $file = $this->outer[$file] ?? null) {
            $definition = $this->files[$file][$key] ?? null;
            if ($definition !== null) {
                $this->used[spl_object_id($definition)] = true;

                return;
            }
        }
    }
}
