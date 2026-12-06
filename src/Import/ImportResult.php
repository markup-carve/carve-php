<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use stdClass;

/**
 * C2-M-001: the tree of an import, its canonical Carve source and the diagnostics record.
 */
final class ImportResult
{
    /**
     * The nesting the importer encodes the document with.
     *
     * @var int
     */
    private const JSON_DEPTH = 100000;

    /**
     * The document, read back by the tree reader (C2-A-188). It is built on its first read.
     */
    public readonly Document $tree;

    /**
     * The engine tree `tree` is built from, until it is.
     */
    private ?Node $internalTree = null;

    /**
     * The document in JSON form, without positions. An importer result decodes it on its first read, so the import
     * never holds it next to `tree` unasked.
     *
     * @var array<string, mixed>
     */
    public readonly array $document;

    /**
     * The JSON text `document` is decoded from, until it is.
     */
    private ?string $documentJson = null;

    /**
     * The JSON text `tree` is read from on its first read, for a result whose import skipped the tree check.
     */
    private ?string $treeJson = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document|\MarkupCarve\Carve\Node|null $tree The document, read back by the tree
     *   reader (C2-A-188). Internal: an engine tree, or null to read it from `$documentJson` on the first read of
     *   `tree` (carve-php#5965).
     * @param array<string, mixed> $document The document in JSON form, without positions.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics The importer's entries, then the writer's.
     * @param string $source The canonical source (C2-M-074).
     * @param int $suppressedDiagnostics The losses `maxLosses` held back (C2-H-205).
     * @param string|null $documentJson Internal: the JSON text of the document, decoded in place of `$document` when
     *   `document` is first read (carve-php#5627).
     * @param bool $hasRefusingLoss Whether an unallowed writer loss exists, including a suppressed one.
     * @param bool $hasUnallowedLoss Whether an unallowed render loss exists, including a suppressed one.
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(
        Document|Node|null $tree,
        array $document,
        public readonly array $diagnostics,
        public readonly string $source,
        public readonly int $suppressedDiagnostics = 0,
        ?string $documentJson = null,
        public readonly bool $hasRefusingLoss = false,
        public readonly bool $hasUnallowedLoss = false,
    ) {
        if ($tree instanceof Document) {
            $this->tree = $tree;
        } elseif ($tree !== null) {
            $this->internalTree = $tree;
            unset($this->tree);
        } elseif ($documentJson !== null) {
            $this->treeJson = $documentJson;
            unset($this->tree);
        } else {
            throw new InvalidArgumentException('An import result without a tree needs its JSON text');
        }
        if ($documentJson === null) {
            $this->document = $document;

            return;
        }
        $this->documentJson = $documentJson;
        // Unset while uninitialized, the property sends its first read to `__get()`.
        unset($this->document);
    }

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code, $this->diagnostics);
    }

    /**
     * @param string $name
     *
     * @throws \MarkupCarve\Carve\Json\TreeError ! A lazily read tree the reader refuses: an engine defect.
     *
     * @return \MarkupCarve\Carve\Ast\Generated\Document|array<string, mixed>|null
     */
    public function __get(string $name): Document|array|null
    {
        if ($name === 'tree' && ($this->treeJson !== null || $this->internalTree !== null)) {
            $this->tree = $this->typedTree();

            return $this->tree;
        }
        if ($name !== 'document' || $this->documentJson === null) {
            // As PHP reports a read of an undeclared property.
            trigger_error('Undefined property: ' . self::class . '::$' . $name, E_USER_WARNING);

            return null;
        }
        $document = json_decode($this->documentJson, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        $this->document = is_array($document) ? $document : [];
        $this->documentJson = null;

        return $this->document;
    }

    /**
     * The readonly tree, read from the JSON text where the import kept it: the engine tree is released first, so a
     * large import never holds both trees.
     */
    private function typedTree(): Document
    {
        $internal = $this->internalTree;
        $this->internalTree = null;
        $json = $this->treeJson ?? $this->documentJson;
        if ($this->treeJson !== null) {
            TreeReader::read($this->treeJson);
        }
        $this->treeJson = null;
        if ($json === null) {
            assert($internal !== null);

            return TypedTree::fromInternal($internal, null);
        }
        unset($internal);
        $decoded = json_decode($json, false, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        assert($decoded instanceof stdClass);

        return TypedTree::document($decoded);
    }

    public function __isset(string $name): bool
    {
        return ($name === 'document' && $this->documentJson !== null)
            || ($name === 'tree' && ($this->treeJson !== null || $this->internalTree !== null));
    }

    /**
     * The fields as before the lazy `document`, decoded: `unserialize()` restores no unset property.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'tree' => $this->tree,
            'document' => $this->document,
            'diagnostics' => $this->diagnostics,
            'source' => $this->source,
            'suppressedDiagnostics' => $this->suppressedDiagnostics,
            'hasRefusingLoss' => $this->hasRefusingLoss,
            'hasUnallowedLoss' => $this->hasUnallowedLoss,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $tree = $data['tree'] ?? null;
        $this->tree = $tree instanceof Document ? $tree : new Document([], '2.0');
        // A payload of a result serialized before `__serialize()` holds the undecoded JSON as a private field.
        $json = $data["\0" . self::class . "\0documentJson"] ?? null;
        $document = $data['document'] ?? (is_string($json) ? json_decode($json, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR) : []);
        $this->document = is_array($document) ? $document : [];
        $diagnostics = $data['diagnostics'] ?? [];
        $this->diagnostics = is_array($diagnostics)
            ? array_filter($diagnostics, static fn (mixed $d): bool => $d instanceof Diagnostic)
            : [];
        $source = $data['source'] ?? '';
        $this->source = is_string($source) ? $source : '';
        $suppressed = $data['suppressedDiagnostics'] ?? 0;
        $this->suppressedDiagnostics = is_int($suppressed) ? $suppressed : 0;
        $this->hasRefusingLoss = ($data['hasRefusingLoss'] ?? false) === true;
        $this->hasUnallowedLoss = ($data['hasUnallowedLoss'] ?? false) === true;
    }
}
