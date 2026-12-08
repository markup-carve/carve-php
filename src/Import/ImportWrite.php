<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use JsonException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\DecodedExpansions;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeError;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Writer\HeapPages;
use MarkupCarve\Carve\Writer\Kinds;
use MarkupCarve\Carve\Writer\Writer;

/**
 * The finished import arrays as the returned tree, its JSON text, and the nearest source the writer gives for the tree.
 * The tree is built from the arrays, which it releases as it goes, so the arrays and the tree are never held in full
 * together and no decoded copy of the text exists.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class ImportWrite
{
    /**
     * Heap the arrays leave free that is worth handing back before the tree is built.
     *
     * @var int
     */
    private const FREED = 4 * 1024 * 1024;

    public Document $tree;

    public string $json = '';

    public string $source = '';

    /**
     * The writer's losses, then the importer's own scans of the finished tree (C2-M-074).
     *
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $losses = [];

    /**
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param bool $readsSupplied False for the importer's own trees (`$readsSupplied` of the writer).
     * @param bool $keepsJson Whether the caller reads the JSON text; otherwise `json` stays empty.
     */
    public function __construct(
        private ImportContext $context,
        private bool $readsSupplied,
        private bool $keepsJson = true,
    ) {
    }

    /**
     * Builds and writes the tree. The arrays, node kinds as cases, are emptied.
     *
     * @param-out array<DecodedValue> $document
     *
     * @param array<string, DecodedValue> $document
     *
     * @throws \MarkupCarve\Carve\Json\TreeError ! An engine defect.
     */
    public function write(array &$document): void
    {
        $abbreviations = $this->context->abbreviations;
        // Checked here so a document that cannot need the class does not compile it.
        $abbreviationLosses = $abbreviations === [] ? [] : AbbreviationLosses::find($document, $abbreviations);
        // The writer reads the caption roles the returned tree drops.
        $writerTree = $this->context->captionRole ? $this->copied($document) : null;
        $captionLosses = (new CaptionRoles($this->context->captionRole))->take($document);
        $autolinkLosses = (new AutolinkLosses($this->context->autolink))->find($document);
        $json = self::encode($document);
        if ($this->dropsExpansions($json, $document)) {
            // The tree keeps the expansions the reader's budget allows (C2-A-171); the writer reads them all.
            $writerTree ??= $this->copied($document);
            $document = [];
            $tree = self::readJson($json);
        } else {
            HeapPages::release(self::FREED);
            $tree = TypedTree::consumeArray($document);
        }
        if (!$this->keepsJson) {
            $json = '';
        }
        $parked = new JsonPark($json);
        $written = Writer::writeWithDiagnostics($writerTree ?? $tree, readsSupplied: $this->readsSupplied);
        unset($writerTree);
        $this->json = $parked->take();
        $this->tree = $tree;
        $this->source = $written->source;
        $losses = new ImportLossDedupe($written->diagnostics);
        $losses->append($abbreviationLosses);
        $losses->append($captionLosses);
        $losses->append($autolinkLosses);
        $this->losses = $losses->all();
    }

    /**
     * @param array<DecodedValue> $document
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     */
    public static function encode(array $document): string
    {
        $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE, 100000);
        if ($json === false) {
            throw new ImportInputError('The input exceeds the nesting limits of a tree (C2-A-171)');
        }

        return $json;
    }

    /**
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     * @throws \MarkupCarve\Carve\Json\TreeError
     */
    public static function readJson(string $json): Document
    {
        try {
            return TreeReader::document($json);
        } catch (TreeError $e) {
            if (
                $e->reason === 'depth'
                || ($e->pointer === '' && $e->getPrevious() instanceof JsonException)
            ) {
                throw new ImportInputError('The input exceeds the nesting limits of a tree (C2-A-171)');
            }

            throw $e;
        }
    }

    /**
     * Whether the tree reader would drop an abbreviation expansion past its budget: only a text over the budget can.
     *
     * @param string $json
     * @param array<DecodedValue> $document
     */
    private function dropsExpansions(string $json, array $document): bool
    {
        if (strlen($json) <= DecodedExpansions::MIN_BUDGET || !str_contains($json, '"expansion":')) {
            return false;
        }
        $total = 0;
        $pending = [$document];
        while (($value = array_pop($pending)) !== null) {
            $expansion = $value['expansion'] ?? null;
            if (Kinds::of($value) === NodeType::Abbreviation && is_string($expansion)) {
                $total += strlen(str_replace("\0", "\u{FFFD}", $expansion));
            }
            foreach ($value as $key => $item) {
                if (is_array($item) && !isset(TreeDepth::OPAQUE_FIELDS[$key])) {
                    $pending[] = $item;
                }
            }
        }

        return $total > DecodedExpansions::MIN_BUDGET;
    }

    /**
     * The tree of the arrays, which stay as they are.
     *
     * @param array<DecodedValue> $document
     *
     * @throws \MarkupCarve\Carve\Json\TreeError ! An engine defect.
     */
    private function copied(array $document): Document
    {
        return TypedTree::consumeArray($document);
    }
}
