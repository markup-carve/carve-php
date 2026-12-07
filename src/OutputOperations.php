<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\CoreLayout;
use MarkupCarve\Carve\Html\DiffRenderer;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Import\Bbcode\BbcodeImporter;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Import\PublishedHeadingIds;
use MarkupCarve\Carve\Import\SimpleGfm;
use MarkupCarve\Carve\Include\Selection;
use MarkupCarve\Carve\Inline\InlineTally;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Lint\Linter;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;

/**
 * Operations extracted from the facade without changing their call contract.
 *
 * @internal
 */
trait OutputOperations
{
/**
 * Carve source to HTML; `render()` takes a tree as well.
 *
 * @param string $source
 * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
 * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host PHP-only render switches.
 *
 * @return string
 */
    public static function toHtml(string $source, TypedOptions|array $options = [], ?PhpRender $host = null): string
    {
        $opts = $options instanceof TypedOptions
            ? $options->toInternalFor(['parse', 'resolve', 'render'])
            : Options::from(self::normalize($options), ['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return PlainText::withTextTypography(
            $opts->smartTypography,
            $opts->quotes,
            static fn (): string => self::sourceHtml($source, $options, $opts),
        );
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Options $opts
     *
     * @throws \MarkupCarve\Carve\RenderError
     *
     * @return string
     */
    private static function sourceHtml(string $source, TypedOptions|array $options, Options $opts): string
    {
        if (self::registeredTransforms($opts->extensions) !== []) {
            return self::transformedHtml($source, $options, $opts);
        }
        self::checkRenderInput($source, $opts);
        $unselected = $options === [] || ($options instanceof TypedOptions && $options->isUnselected());
        if ($unselected && $opts->extensions === [] && !$opts->xhtml && !$opts->stripAuthoredStyle) {
            $html = CoreLayout::render($source);
            if ($html !== null) {
                return $html;
            }
        }
        $gc = self::collectorOff();
        try {
            $tally = new InlineTally();
            [$doc, , $hasInclude] = self::stages($source, tally: $tally);
            self::expand($doc, new Findings(), $opts, $hasInclude, $tally);
            if ($opts->extensions !== []) {
                $linkKeys = self::linkKeysByFile($doc);
                Extensions::apply(
                    $doc,
                    $opts->extensions,
                    static fn (Node $div): string => self::divBody($div, $linkKeys[$div->file ?? ''] ?? []),
                    source: $source,
                );
            }
            SnippetExpander::expand($doc, $opts->roundtrip, $opts->extensions === []);
            // The resolve hands its lists to the renderer, which then skips its own walk of the tree.
            $facts = Resolver::resolve($doc, $source, $opts, true)->facts;
            HeadingShift::apply($doc, $opts->headingShift, $opts->rendered);
        } finally {
            if ($gc) {
                gc_enable();
            }
        }

        [$html, $log] = HtmlRenderer::renderWithLog($doc, $opts, $source, $facts, true);
        if ($opts->strictLosses && $log->entries !== []) {
            throw new RenderError();
        }

        return $html;
    }

    /**
     * Carve source to the bare tree as JSON (C2-A-012), with positions.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     *
     * @return string
     */
    public static function toJson(string $source, TypedOptions|array $options = []): string
    {
        return TreeEncoder::json(self::parse($source, $options), $source);
    }

    /**
     * C2-W-103, C2-W-109: the lint findings of a source, with the catalog messages, byte ranges and tree paths. Options:
     * `rules` (rule id to `on` or `off`), `platforms` (`['github']`), `upgrade` (`true` turns on the 0.1 migration notices,
     * which also run for a document whose line-1 frontmatter declares `carve: 0.1`; C2-W-156), `headingIds` (C2-T-042) and
     * `includes`, which lints the included files too (C2-N-085). Nothing of lint runs unless this is called.
     *
     * @param \MarkupCarve\Carve\PreparedLint|string $source
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function lint(PreparedLint|string $source, TypedOptions|array $options = []): array
    {
        if ($options instanceof TypedOptions) {
            if ($source instanceof PreparedLint) {
                throw new OptionError('option lint: options belong to prepareLint');
            }

            return Linter::lint($source, $options);
        }

        return Linter::lint($source, self::normalize($options));
    }

    public static function prepareLint(string $source, ?TypedOptions $options = null): PreparedLint
    {
        return Linter::prepare($source, $options ?? TypedOptions::defaults());
    }

    /**
     * The HTML importer (import-html.md): the tree, the canonical source and the diagnostics of an HTML string. Options:
     * `adapter` (C2-M-102), `rawHtml` (C2-M-066), `labels` (C2-M-101), `listTable` (C2-M-112), `maxNodes`,
     * `maxDepth` (the deepest element nesting, carve-js#5846) and `strictLosses` (C2-M-082): an unallowed loss refuses
     * the import with `RenderError` and returns no tree or source. Needs `ext-dom`.
     *
     * @param string $html
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\RenderError ! An unallowed loss under `strictLosses`.
     *
     * @return \MarkupCarve\Carve\Import\ImportResult
     */
    public static function importHtml(string $html, TypedOptions|array $options = []): ImportResult
    {
        $input = $options instanceof TypedOptions ? $options->toHtmlImportArray() : self::normalize($options);

        return HtmlImporter::refuseStrictLosses(HtmlImporter::import($html, $input), $input);
    }

    /**
     * C2-N-083: the includes of a tree in tree order. Source is parsed first with `$options`, which then needs `includes`
     * for any include to be read.
     *
     * @param \MarkupCarve\Carve\Node|string $input A tree of `parse()` or `decodeTree()`, or Carve source.
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     *
     * @return array<array{path: string, from: string|null, file: string|null, read: bool}>
     */
    public static function includeDependencies(Node|string $input, TypedOptions|array $options = []): array
    {
        $opts = $options instanceof TypedOptions
            ? $options->toInternalFor(['parse', 'resolve'])
            : Options::from(self::normalize($options));
        if ($input instanceof Node) {
            $input->syncKinds();
        }
        $doc = is_string($input) ? self::parse($input, $options) : $input;
        $out = [];
        $stack = [[$doc, $opts->includeFile]];
        while ($stack !== []) {
            [$node, $from] = array_pop($stack);
            if ($node->kind === NodeType::IncludeNode) {
                $file = is_string($node->f['file'] ?? null) ? $node->f['file'] : null;
                $out[] = [

                    'path' => is_string($node->f['path'] ?? null) ? $node->f['path'] : '',
                    'from' => $from,
                    'file' => $file,
                    'read' => $file !== null,
                ];
                if ($file !== null) {
                    $from = $file;
                }
            }
            foreach (array_reverse($node->children ?? []) as $child) {
                $stack[] = [$child, $from];
            }
        }

        return $out;
    }

    /**
     * C2-N-037 to C2-N-041: where the region `$name` of an included file's source lies, as an include directive in
     * `$mode` (`carve` or `code`) selects it. `start` and `end` are the one-based first and last selected line; an empty
     * region has `end` one less than `start`. Where the directive would report `include-region-invalid`, `ok` is false.
     *
     * @throws \MarkupCarve\Carve\OptionError For a mode other than `carve` or `code`.
     *
     * @return array{ok: true, start: int, end: int}|array{ok: false, rule: 'include-region-invalid'}
     */
    public static function selectIncludeRegion(string $source, string $name, string $mode): array
    {
        if ($mode !== 'carve' && $mode !== 'code') {
            throw new OptionError('Include region mode must be carve or code');
        }
        $range = Selection::regionLines($source, $name, $mode === 'code');

        return $range === null
            ? ['ok' => false, 'rule' => 'include-region-invalid']
            : ['ok' => true, 'start' => $range[0], 'end' => $range[1]];
    }

    /**
     * C2-W-001: the canonical source of a tree; throws `CarveWriteError` when the tree holds what no source spells.
     * A successful call returns the canonical Carve source string.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree A tree, or the decoded AST JSON of `toJson()`.
     * @param array<string, mixed>|null $layout Sidecar facts by path (C2-L-046); null writes the defaults (C2-L-015).
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     *
     * @return string
     */
    public static function write(Node|array $tree, ?array $layout = null, TypedOptions|array $options = []): string
    {
        $input = $options instanceof TypedOptions ? $options->toFormatArray() : self::normalize($options);

        return Writer::write(self::treeArray($tree), $layout, $input);
    }

    /**
     * `write()` with the writer losses as diagnostics instead of a `CarveWriteError` (C2-W-134).
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree
     * @param array<string, mixed>|null $layout
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function writeWithDiagnostics(
        Node|array $tree,
        ?array $layout = null,
        TypedOptions|array $options = [],
    ): WriteResult {
        $input = $options instanceof TypedOptions ? $options->toFormatArray() : self::normalize($options);

        return Writer::writeWithDiagnostics(self::treeArray($tree), $layout, $input);
    }

    /**
     * C2-W-100: parse and write again.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     * @param array<string, mixed>|null $layout
     *
     * @return string
     */
    public static function format(string $source, TypedOptions|array $options = [], ?array $layout = null): string
    {
        $input = $options instanceof TypedOptions ? $options->toFormatArray() : self::normalize($options);

        return Writer::format($source, $input, $layout);
    }

    /**
     * `format()` with the writer losses as diagnostics (C2-W-134).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     * @param array<string, mixed>|null $layout
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    public static function formatWithDiagnostics(
        string $source,
        TypedOptions|array $options = [],
        ?array $layout = null,
    ): WriteResult {
        $input = $options instanceof TypedOptions ? $options->toFormatArray() : self::normalize($options);

        return Writer::formatWithDiagnostics($source, $input, $layout);
    }

    /**
     * C2-T-005 `render`: the HTML of Carve source or of a tree. A tree is a `Node` of `parse()` or `decodeTree()`, or the
     * decoded AST JSON as an array; it is validated (C2-A-188) and resolved again with the render options on a copy, so
     * the caller's tree is not changed.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host PHP-only render switches.
     *
     * @return string
     */
    public static function render(Node|array|string $input, TypedOptions|array $options = [], ?PhpRender $host = null): string
    {
        if (is_string($input)) {
            return self::toHtml($input, $options, $host);
        }
        $opts = $options instanceof TypedOptions
            ? $options->toInternalFor(['parse', 'resolve', 'render'])
            : Options::from(self::normalize($options), ['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return PlainText::withTextTypography(
            $opts->smartTypography,
            $opts->quotes,
            static fn (): string => self::treeHtml($input, $options, $opts),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $input
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Options $opts
     *
     * @throws \MarkupCarve\Carve\RenderError
     *
     * @return string
     */
    private static function treeHtml(Node|array $input, TypedOptions|array $options, Options $opts): string
    {
        if (self::registeredTransforms($opts->extensions) !== []) {
            return self::transformedHtml($input, $options, $opts);
        }
        [$doc, $source, $facts] = self::resolvedTree($input, $opts);
        HeadingShift::apply($doc, $opts->headingShift, $opts->rendered);
        [$html, $log] = HtmlRenderer::renderWithLog($doc, $opts, $source, $facts, true);
        if ($opts->strictLosses && $log->entries !== []) {
            throw new RenderError();
        }

        return $html;
    }

    /**
     * C2-H-219: render the change between two document trees as an HTML fragment.
     *
     * @param \MarkupCarve\Carve\Node $before
     * @param \MarkupCarve\Carve\Node $after
     * @param array<string, mixed> $options Render options as for render().
     */
    public static function renderDiff(Node $before, Node $after, array $options = []): string
    {
        return DiffRenderer::render($before, $after, $options);
    }

    /**
     * Render the complete document before delivering it to the sink. A failed render never calls the sink.
     *
     * @param string $source
     * @param callable(string): void $sink
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host PHP-only render switches.
     *
     * @return 'complete'
     */
    public static function tryRenderHtmlStreaming(
        string $source,
        callable $sink,
        TypedOptions|array $options = [],
        ?PhpRender $host = null,
    ): string {
        $html = self::render($source, $options, $host);
        $sink($html);

        return 'complete';
    }

    /**
     * C2-T-005 `importDocument`: the importer for `from`: `html` (the default), `markdown`, `gfm` and `djot` through the
     * HTML hub, or `bbcode` (C2-T-076), which takes the loss options only. `rawHtml` applies to HTML only; a hub import
     * always keeps the raw content of its input. Markdown and GFM
     * leave dollar math literal by default; `['math' => true]` enables `$x$` and `$$` math conversion for these formats.
     * `fencedDivs`, `attributes` and `inlineFootnotes` opt into Carve spellings in Markdown/GFM; `abbreviations` defaults
     * to true for GFM and false for Markdown. `preserveHeadingIds` accepts a list of published heading ids for Markdown,
     * GFM and Djot.
     *
     * @param string $input
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options `from`, `rawHtml`, `strictLosses`;
     *   `math` enables dollar math for Markdown/GFM.
     *   `preserveHeadingIds` (Markdown/GFM/Djot, carve#7116) gives the published id of each heading in document order, and
     *   each id the renderer would not generate becomes the heading's authored id; another count throws `ImportInputError`.
     * @param \MarkupCarve\Carve\Generated\Option\PhpImport|null $host PHP-only import switches.
     *
     * @throws \MarkupCarve\Carve\OptionError
     * @throws \MarkupCarve\Carve\RenderError ! An HTML or BBCode import with an unallowed loss under `strictLosses`.
     * @throws \MarkupCarve\Carve\Import\ImportInputError ! An input the library or the HTML importer refuses, a missing
     *   library, or a Markdown inline block past 16,384 inline candidate positions.
     *
     * @return \MarkupCarve\Carve\Import\ImportResult
     */
    public static function importDocument(string $input, TypedOptions|array $options = [], ?PhpImport $host = null): ImportResult
    {
        $plainGfm = $options instanceof TypedOptions
            ? $host?->usesSimpleGfm($options) === true
            : ($options['from'] ?? null) === ImportFormat::Gfm->value && count($options) === 1;
        $host?->assertTypedOptions($options instanceof TypedOptions);
        $options = self::importArray($options, $host);
        $from = $options['from'] ?? ImportFormat::Html->value;
        $format = is_string($from) ? ImportFormat::tryFrom($from) : null;
        $simple = SimpleGfm::importWhenDefault($input, $plainGfm);
        if ($simple !== null) {
            return $simple;
        }
        unset($options['from']);
        $headingIds = null;
        if (array_key_exists('preserveHeadingIds', $options)) {
            $headingIds = PublishedHeadingIds::read($options['preserveHeadingIds']);
            if ($format === null || $format === ImportFormat::Html || $format === ImportFormat::Bbcode) {
                throw new OptionError('option preserveHeadingIds: Markdown, GFM or Djot only');
            }
            unset($options['preserveHeadingIds']);
        }
        if ($format === ImportFormat::Html || $format === ImportFormat::Bbcode) {
            return self::importWithoutHub($input, $format, $options);
        }
        if ($format === null) {
            throw new OptionError('option from: unknown input format ' . (is_string($from) ? $from : get_debug_type($from)));
        }
        self::refuseHtmlBudgets($options);
        $math = self::hubFlag($options, 'math', $format);
        $highlight = self::hubFlag($options, 'highlight', $format);
        $fencedDivs = self::hubFlag($options, 'fencedDivs', $format);
        $attributes = self::hubFlag($options, 'attributes', $format);
        $inlineFootnotes = self::hubFlag($options, 'inlineFootnotes', $format);
        $abbreviations = self::hubFlag($options, 'abbreviations', $format, $format === ImportFormat::Gfm);
        $options = self::normalize($options);
        Options::from($options);

        return HubImporter::import(
            $input,
            $format,
            $options,
            math: $math,
            highlight: $highlight,
            headingIds: $headingIds,
            fencedDivs: $fencedDivs,
            attributes: $attributes,
            inlineFootnotes: $inlineFootnotes,
            abbreviations: $abbreviations,
        );
    }

    /**
     * The import options as an array; a BBCode import has only the options the caller chose (C2-T-076).
     *
     * @param \MarkupCarve\Carve\Generated\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Generated\Option\PhpImport|null $host
     *
     * @return array<string, mixed>
     */
    private static function importArray(TypedOptions|array $options, ?PhpImport $host): array
    {
        if (!$options instanceof TypedOptions) {
            return $options;
        }
        if ($host?->from !== ImportFormat::Bbcode) {
            return $options->toDocumentImportArray($host);
        }
        $options->assertFor(['import']);

        return $options->toSelectedArray() + $host->toArray();
    }

    /**
     * The HTML and BBCode importers, which take no hub switch.
     *
     * @param string $input
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     * @param array<string, mixed> $options
     */
    private static function importWithoutHub(string $input, ImportFormat $format, array $options): ImportResult
    {
        if ($format === ImportFormat::Bbcode) {
            return HtmlImporter::refuseStrictLosses(
                BbcodeImporter::import($input, BbcodeImporter::options(self::normalize($options))),
                $options,
            );
        }
        foreach (['fencedDivs', 'attributes', 'inlineFootnotes', 'abbreviations'] as $name) {
            self::hubFlag($options, $name, $format);
        }

        return self::importHtml($input, $options);
    }
}
