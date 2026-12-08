<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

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
     * The document, read back by the tree reader (C2-A-188). It is built on its first read.
     */
    public readonly Document $tree;

    /**
     * The JSON text `tree` is read from on its first read, for a result whose import skipped the tree check.
     */
    private ?string $treeJson = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document|string $tree The document, or its JSON text read on the first
     *   read of `tree` (carve-php#5965).
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics The importer's entries, then the writer's.
     * @param string $source The canonical source (C2-M-074).
     * @param int $suppressedDiagnostics The losses `maxLosses` held back (C2-H-205).
     */
    private function __construct(
        Document|string $tree,
        public readonly array $diagnostics,
        public readonly string $source,
        public readonly int $suppressedDiagnostics,
    ) {
        if ($tree instanceof Document) {
            $this->tree = $tree;

            return;
        }
        $this->treeJson = $tree;
        // Unset while uninitialized, the property sends its first read to `__get()`.
        unset($this->tree);
    }

    /**
     * @internal Built by the importers.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document|string $tree The document, or its JSON text.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param string $source
     * @param int $suppressedDiagnostics
     */
    public static function of(Document|string $tree, array $diagnostics, string $source, int $suppressedDiagnostics = 0): self
    {
        return new self($tree, $diagnostics, $source, $suppressedDiagnostics);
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

    public function __isset(string $name): bool
    {
        return $name === 'tree' && $this->treeJson !== null;
    }

    /**
     * The fields with the tree read: `unserialize()` restores no unset property.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'tree' => $this->tree,
            'diagnostics' => $this->diagnostics,
            'source' => $this->source,
            'suppressedDiagnostics' => $this->suppressedDiagnostics,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $tree = $data['tree'] ?? null;
        $this->tree = $tree instanceof Document ? $tree : new Document([], AstVersion::CURRENT);
        $diagnostics = $data['diagnostics'] ?? [];
        $this->diagnostics = array_filter((array)$diagnostics, static fn (mixed $d): bool => $d instanceof Diagnostic);
        $source = $data['source'] ?? '';
        $this->source = is_string($source) ? $source : '';
        $suppressed = $data['suppressedDiagnostics'] ?? 0;
        $this->suppressedDiagnostics = is_int($suppressed) ? $suppressed : 0;
    }
}
