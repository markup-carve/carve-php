<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeReader;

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
     * Internal JSON form, decoded only when an array consumer asks for it.
     *
     * @var array<string, mixed>
     */
    private readonly array $decodedTree;

    /**
     * The JSON text `document` is decoded from, until it is.
     */
    private ?string $documentJson = null;

    /**
     * The JSON text `tree` is read from on its first read, for a result whose import skipped the tree check.
     */
    private ?string $treeJson = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $tree The document, read back by the tree reader (C2-A-188).
     *   Internal: null reads it from `$documentJson` on the first read of `tree` (carve-php#5965).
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
        ?Document $tree,
        array $document,
        public readonly array $diagnostics,
        public readonly string $source,
        public readonly int $suppressedDiagnostics = 0,
        ?string $documentJson = null,
        public readonly bool $hasRefusingLoss = false,
        public readonly bool $hasUnallowedLoss = false,
    ) {
        if ($tree !== null) {
            $this->tree = $tree;
        } elseif ($documentJson !== null) {
            $this->treeJson = $documentJson;
            unset($this->tree);
        } else {
            throw new InvalidArgumentException('An import result without a tree needs its JSON text');
        }
        if ($documentJson === null) {
            $this->decodedTree = $document;

            return;
        }
        $this->documentJson = $documentJson;
        // Unset while uninitialized, the property sends its first read to `__get()`.
        unset($this->decodedTree);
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
     * @return \MarkupCarve\Carve\Ast\Generated\Document|null
     */
    public function __get(string $name): ?Document
    {
        if ($name === 'tree' && $this->treeJson !== null) {
            $this->tree = TreeReader::document($this->treeJson);
            $this->treeJson = null;

            return $this->tree;
        }
        // As PHP reports a read of an undeclared property.
        trigger_error('Undefined property: ' . self::class . '::$' . $name, E_USER_WARNING);

        return null;
    }

    /**
     * Decode the imported tree as a JSON-shaped array for legacy array consumers.
     *
     * @return array<string, mixed>
     */
    public function treeArray(): array
    {
        if ($this->documentJson !== null) {
            $decoded = json_decode($this->documentJson, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
            $tree = [];
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (is_string($key)) {
                        $tree[$key] = $value;
                    }
                }
            }
            $this->decodedTree = $tree;
            $this->documentJson = null;
        }

        return $this->decodedTree;
    }

    public function __isset(string $name): bool
    {
        return $name === 'tree' && $this->treeJson !== null;
    }

    /**
     * The fields with the optional decoded tree array: `unserialize()` restores no unset property.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'tree' => $this->tree,
            'treeArray' => $this->treeArray(),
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
        $data += [
            'tree' => null,
            'diagnostics' => [],
            'source' => '',
            'suppressedDiagnostics' => 0,
            'hasRefusingLoss' => false,
            'hasUnallowedLoss' => false,
        ];
        $tree = $data['tree'];
        $this->tree = $tree instanceof Document ? $tree : new Document([], AstVersion::CURRENT);
        // A payload of a result serialized before `__serialize()` holds the undecoded JSON as a private field.
        $json = $data["\0" . self::class . "\0documentJson"] ?? null;
        $treeArray = $data['treeArray'] ?? $data['document']
            ?? (is_string($json) ? json_decode($json, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR) : []);
        $decoded = [];
        if (is_array($treeArray)) {
            foreach ($treeArray as $key => $value) {
                if (is_string($key)) {
                    $decoded[$key] = $value;
                }
            }
        }
        $this->decodedTree = $decoded;
        $diagnostics = $data['diagnostics'];
        $this->diagnostics = array_filter((array)$diagnostics, static fn (mixed $d): bool => $d instanceof Diagnostic);
        $source = $data['source'];
        $this->source = is_string($source) ? $source : '';
        $suppressed = $data['suppressedDiagnostics'];
        $this->suppressedDiagnostics = is_int($suppressed) ? $suppressed : 0;
        $this->hasRefusingLoss = $data['hasRefusingLoss'] === true;
        $this->hasUnallowedLoss = $data['hasUnallowedLoss'] === true;
    }
}
