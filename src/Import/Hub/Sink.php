<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Import\ImportResult;

/**
 * What a hub import keeps outside the library HTML: the frontmatter and the raw blocks behind their placeholders.
 *
 * @internal
 */
final class Sink
{
    /**
     * First authored GFM table note label by its folded form, shared by the source scan and HTML renderer.
     *
     * @var array<string, string>|null
     */
    public ?array $gfmTableDefinitions = null;

    /**
     * The authored fallback for a percent-encoded table note label when that encoded key is already taken.
     *
     * @var array<string, string>
     */
    public array $spaceLabelRestore = [];

    public function restoreTableShadows(ImportResult $result): ImportResult
    {
        if ($this->tableShadowRestore === []) {
            return $result;
        }

        return new ImportResult(
            $result->tree,
            $result->diagnostics,
            strtr($result->source, $this->tableShadowRestore),
            $result->suppressedDiagnostics,
        );
    }

    public ?string $frontmatterFormat = null;

    public string $frontmatter = '';

    /**
     * The Markdown body whose line numbers the library reports, after removing frontmatter.
     */
    public string $markdownBody = '';

    /**
     * The marker of `DjotCommentSpaces`, when the Djot input has a braced comment.
     */
    public ?string $djotSpaceMarker = null;

    public ?string $djotAltCarrier = null;

    public ?string $djotNoteRoleCarrier = null;

    public RawPlaceholders $raw;

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $losses = [];

    /**
     * The 1-based input lines of fence openers whose info holds more than the language (carve#7851).
     *
     * @var array<int>
     */
    public array $fenceMetaLines = [];

    /**
     * The GFM source constructs `GfmAssessments` read (carve#7059).
     *
     * @var array<array{type: string, line: int, parent: int|null, denied?: bool, url?: string|null, label?: string}>
     */
    public array $assessments = [];

    /**
     * carve#7172: the key the HTML importer reads for a GFM note, mapped to its first definition's label as written.
     *
     * @var array<string, string>
     */
    public array $noteLabels = [];

    /**
     * @var array<string, string> Temporary GFM table labels to replace in the written source.
     */
    public array $tableShadowRestore = [];

    /**
     * @var array<array{key: string, before: int}> The place of Djot notes among their source blocks.
     */
    public array $djotNotePositions = [];

    /**
     * carve#7237: the links a Djot import rendered inside another link.
     */
    public ?DjotNestedLinks $djotNestedLinks = null;

    /**
     * @var array<string, true>
     */
    public array $djotAuthoredReferenceKeys = [];

    /**
     * carve#7561: the Djot render holds authored markup that the HTML importer could take for note markup.
     */
    public bool $djotNoteLikeMarkup = false;

    /**
     * carve#7070: the GFM link reference definitions in source order; null where the input has none to read.
     *
     * @var array<array{type: string, key: string, namespace: string, href: string, tooltip?: string}>|null
     */
    public ?array $definitions = null;

    /**
     * The opt-in Markdown spellings of this import, with their memos.
     */
    public readonly MarkdownDialect $dialect;

    /**
     * @param string $input The input whose text no placeholder may spell (carve#7764).
     * @param \MarkupCarve\Carve\Import\Hub\MarkdownDialect|null $dialect The outer document's, for nested content.
     */
    public function __construct(string $input = '', ?MarkdownDialect $dialect = null)
    {
        $this->raw = new RawPlaceholders($input);
        $this->dialect = $dialect ?? new MarkdownDialect();
    }

    public static function escape(string $value): string
    {
        return str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], $value);
    }

    /**
     * C2-M-065: a raw block is a placeholder comment the hub swaps back for the block after the import.
     */
    public function rawBlock(string $format, string $value): string
    {
        return $this->raw->add($format, $value);
    }

    /**
     * C2-H-186: inline raw content is the `data-carve-raw` carrier.
     */
    public static function rawInline(string $format, string $value): string
    {
        return '<span data-carve-raw="' . self::escape($format) . '">' . self::escape($value) . '</span>';
    }
}
