<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use JsonException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\DecodedExpansions;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Writer\HeapPages;
use MarkupCarve\Carve\Writer\Kinds;
use MarkupCarve\Carve\Writer\StrayCode;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteResult;
use MarkupCarve\Carve\Writer\WriteSession;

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
     * @var string
     */
    private const TOO_DEEP = 'The input exceeds the nesting limits of a tree (C2-A-171)';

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
     * @param bool $checksText Whether the tree reader checks the JSON text first: a hub's hook changed the arrays the
     *   importer built, so every check of the reader still guards them.
     */
    public function __construct(
        private ImportContext $context,
        private bool $readsSupplied,
        private bool $keepsJson = true,
        private bool $checksText = false,
    ) {
    }

    /**
     * Builds and writes the tree. The arrays, node kinds as cases, are emptied.
     *
     * @param-out array<DecodedValue> $document
     *
     * @param array<string, DecodedValue> $document
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! An engine defect.
     */
    public function write(array &$document): void
    {
        $abbreviations = $this->context->abbreviations;
        // Checked here so a document that cannot need the class does not compile it.
        $abbreviationLosses = $abbreviations === [] ? [] : AbbreviationLosses::find($document, $abbreviations);
        // The writer reads the caption roles the returned tree drops; the copy shares all but the way to a role.
        $roles = new CaptionRoles($this->context->captionRole);
        $returned = $document;
        $captionLosses = $roles->take($returned);
        $autolinkLosses = (new AutolinkLosses($this->context->autolink))->find($returned);
        $json = $this->encode($returned);
        unset($returned);
        if ($this->checksText) {
            $this->check($json);
        }
        $drops = $this->dropsExpansions($json, $document);
        HeapPages::release(self::FREED);
        $writerTree = TypedTree::consumeArray($document);
        // The returned tree keeps the expansions the reader's budget allows (C2-A-171); the writer reads them all.
        $tree = $drops ? $this->readJson($json) : $roles->stripped($writerTree);
        if (!$this->keepsJson) {
            $json = '';
        }
        $parked = new JsonPark($json);
        $session = new WriteSession(new TextWriteContext(importing: true));
        $written = (new StrayCode())->without(
            $writerTree,
            fn (Document $tree): WriteResult => $session->writeWithDiagnostics($tree, readsSupplied: $this->readsSupplied),
            $session->losesOnlyBlocks(...),
        );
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
     * C2-M-112: the losses of a format that reads `listTable` name the option while it is off.
     */
    public function nameListTableOption(EngineOptions $options, bool $readsListTable): void
    {
        if ($readsListTable && !$options->listTable) {
            $this->losses = (new ListTableHint($this->tree))->apply($this->losses);
        }
    }

    /**
     * @param array<DecodedValue> $document
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     */
    public function encode(array $document): string
    {
        $json = (new TreeNumbers())->shortest(json_encode(
            $document,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            DeepJson::DEPTH,
        ));
        if ($json === false) {
            throw new ImportInputError(ImportFormat::Html, ImportInputReason::TooDeep, self::TOO_DEEP);
        }

        return $json;
    }

    /**
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public function readJson(string $json): Document
    {
        try {
            return TreeReader::document($json);
        } catch (CarveTreeError $e) {
            throw $this->refusal($e);
        }
    }

    /**
     * Every check of `readJson()` without the tree.
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function check(string $json): void
    {
        try {
            TreeReader::check($json);
        } catch (CarveTreeError $e) {
            throw $this->refusal($e);
        }
    }

    /**
     * A refused tree deeper than the reader takes is the input's (C2-A-171); any other refusal is an engine defect.
     */
    private function refusal(CarveTreeError $e): ImportInputError|CarveTreeError
    {
        if ($e->reason === TreeErrorReason::TooDeep || ($e->path === '' && $e->getPrevious() instanceof JsonException)) {
            return new ImportInputError(ImportFormat::Html, ImportInputReason::TooDeep, self::TOO_DEEP);
        }

        return $e;
    }

    /**
     * The text as the JSON text spells it: each malformed UTF-8 sequence as U+FFFD.
     */
    private function substituted(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $decoded = json_decode((string)json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));

        return is_string($decoded) ? $decoded : '';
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
                // The cost is the text the tree holds: NUL and invalid UTF-8 read as U+FFFD.
                $total += strlen(str_replace("\0", "\u{FFFD}", $this->substituted($expansion)));
            }
            foreach ($value as $key => $item) {
                if (is_array($item) && !isset(TreeDepth::OPAQUE_FIELDS[$key])) {
                    $pending[] = $item;
                }
            }
        }

        return $total > DecodedExpansions::MIN_BUDGET;
    }
}
