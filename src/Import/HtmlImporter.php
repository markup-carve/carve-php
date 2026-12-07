<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Closure;
use JsonException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeError;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\RenderError;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Writer\HeapPages;
use MarkupCarve\Carve\Writer\Kinds;
use MarkupCarve\Carve\Writer\Writer;
use WeakMap;

/**
 * The HTML importer of import-html.md: HTML in, a 0.2 tree, its canonical source and a diagnostics record out (C2-M-001).
 *
 * @internal
 */
final class HtmlImporter
{
    /**
     * Heap the DOM or the document arrays leave free that is worth handing back before the next tree is built.
     *
     * @var int
     */
    private const FREED = 4 * 1024 * 1024;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\ImportResult, bool>|null
     */
    private static ?WeakMap $refusals = null;

    /**
     * The input bytes up to which the writer reads a titled import back. A larger import keeps the local write: a parse
     * of one 32,000-span paragraph does not fit beside it (carve-php#5664, #5722).
     *
     * @var int
     */
    private const READ_BACK_BYTES = 64 * 1024;

    /**
     * C2-W-040: the containers whose quoted title rereads escapes, which the local write cannot check.
     *
     * @var array<string, true>
     */
    private const QUOTED_TITLES = ['div' => true, 'admonition' => true, 'directive' => true];

    /**
     * Plain opening tags that always add one imported block level in a flow.
     *
     * @var array<string, true>
     */
    private const PLAIN_BLOCK_OPENERS = [
        '<blockquote>' => true,
        '<div>' => true,
        '<aside>' => true,
    ];

    /**
     * HTML flow hosts whose descendants are imported as block children.
     *
     * @var array<string, true>
     */
    private const DEPTH_FLOW_HOSTS = [
        'html' => true,
        'body' => true,
        'blockquote' => true,
    ];

    /**
     * Hosts that contribute at least one imported block level.
     *
     * @var array<string, true>
     */
    private const DEPTH_HTML_CONTAINERS = [
        'blockquote' => true,
    ];

    /**
     * @param string $html
     * @param array<string, mixed> $options `adapter` (C2-M-102), `rawHtml` (C2-M-066), `labels` (C2-M-101), `listTable` (C2-M-112),
     *   `maxNodes`, `maxDepth`, `strictLosses` (C2-M-082), `allowLosses` and `maxLosses` (C2-H-204, C2-H-205).
     * @param bool $legacyParser Read with the libxml parser even where `Dom\HTMLDocument` exists.
     * @param \Closure(\MarkupCarve\Carve\Import\HtmlNode): void|null $prepare The Markdown and Djot hub's carriers, set on the parsed HTML.
     * @param \Closure(array<array<string, mixed>>): array<array<string, mixed>>|null $finish The hub's changes to the imported children.
     * @param \Closure(array<\MarkupCarve\Carve\Diagnostics\Diagnostic>): array<\MarkupCarve\Carve\Diagnostics\Diagnostic>|null $report
     *   The hub's changes to the final diagnostics.
     * @param bool $checksTree Internal: false leaves the tree check to the first read of `tree` (carve-php#5965). The
     *   command line writes only the source.
     * @param bool $gfmAbbreviationWords Internal: the GFM hub checks whole-word edges before resolving authored tags.
     * @param bool $markdownEdges The Markdown and GFM hub: a block's edges keep U+000C (carve#7076).
     * @param bool $djotTerminalBreak The Djot hub keeps a hard break at a block's end.
     * @param \Closure(string, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>): void|null $assess Internal: the GFM hub
     *   reads the encoded document and its diagnostics (carve#7059).
     * @param bool $commentEmptyTerms Internal: a source format through the hub keeps an empty term (carve#7156).
     * @param string|null $djotImageAlt Internal: the Djot hub's carrier for an authored image alt attribute.
     * @param bool $sourceForms Internal: the hub's reference forms are authored in its source format.
     * @param string|null $sourceText Internal: the hub's source text, whose length gives the copy budget (C2-M-119).
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError C2-M-006, or without `ext-dom`.
     * @throws \MarkupCarve\Carve\OptionError ! An option the importer reads has a value it refuses.
     * @throws \MarkupCarve\Carve\Json\TreeError ! A tree the reader refuses for another reason: an engine defect.
     *
     * @return \MarkupCarve\Carve\Import\ImportResult
     */
    public static function import(
        string $html,
        array $options = [],
        bool $legacyParser = false,
        ?Closure $prepare = null,
        ?Closure $finish = null,
        ?Closure $report = null,
        bool $checksTree = true,
        bool $gfmAbbreviationWords = false,
        bool $markdownEdges = false,
        bool $djotTerminalBreak = false,
        ?Closure $assess = null,
        bool $commentEmptyTerms = false,
        ?string $djotImageAlt = null,
        bool $sourceForms = false,
        ?string $sourceText = null,
    ): ImportResult {
        if (!HtmlParser::available()) {
            throw new ImportInputError('HTML import requires the PHP DOM extension (ext-dom)');
        }
        $maxNodes = self::nodeLimit($options);
        $maxDepth = self::depthLimit($options);
        self::validateImportOptions($options);
        $opts = Options::from(array_intersect_key(
            $options,
            [
                'adapter' => true,
                'rawHtml' => true,
                'listTable' => true,
                'labels' => true,
                'strictLosses' => true,
                'allowLosses' => true,
                'maxLosses' => true,
            ],
        ));
        $direct = $opts->adapter === Adapter::Generic && $prepare === null && $finish === null;
        // The caller's budgets run first, so a caller limit throws `ImportLimitError` even past the engine depth guard (0.1).
        $budgeted = $maxNodes !== null || $maxDepth !== null;
        $deepPrefix = $direct && self::exceedsPlainBlockPrefix($html);
        if ($deepPrefix) {
            self::refuseDeepPrefix($budgeted, $maxNodes, $maxDepth);
        }
        // C2-M-003: U+0000 in text is U+FFFD, where the HTML5 parser drops it in body text.
        $parsed = str_replace("\0", "\u{FFFD}", $html);
        $root = HtmlParser::parse($parsed, $legacyParser);
        $nodeBudget = HtmlNodeBudget::check($root, $maxNodes, $maxDepth);
        if ($deepPrefix || ($direct && self::exceedsForeignBlockDepth($root))) {
            throw new ImportInputError('The input exceeds the nesting limits of a tree (C2-A-171)');
        }
        $reportRanges = SourceLocations::assign($html, $root);
        // The generic adapter has no pass, and the common import does not load the editor adapters.
        if ($opts->adapter !== Adapter::Generic) {
            Adapters::apply($root, $opts->adapter);
        }
        if ($prepare !== null) {
            $prepare($root);
        }
        $context = new ImportContext($opts->rawHtml, $opts->labels, CopyBudget::for($html, $sourceText));
        $context->reportRanges = $reportRanges;
        $context->gfmAbbreviationWords = $gfmAbbreviationWords;
        $context->listTable = $opts->listTable;
        $context->markdownEdges = $markdownEdges;
        $context->djotTerminalBreak = $djotTerminalBreak;
        $context->commentEmptyTerms = $commentEmptyTerms;
        $context->djotImageAlt = $djotImageAlt;
        $context->nodeBudget = $nodeBudget;
        self::fragmentWrapperAttributes($html, $context);
        Notes::collect($root->children, $context);
        self::rootLanguage($root, $context);
        foreach ($root->children as $child) {
            self::audit($child, $context);
        }
        Templates::collect($root->children, $context);
        $reader = new BlockReader(new InlineReader($context));
        $children = $root->children === [] ? [] : $reader->flow($root->children, $root, true);
        // The reference rebuild reads the tree, so the hidden sources go first; definitions hold neither.
        $children = Breaks::withoutSources(FigureGroups::repair($children, $context), $context);
        $context->footnotes = Breaks::withoutSources(FigureGroups::repair($context->footnotes, $context), $context);
        $definitions = self::rebuilt($context, $children);
        $definitions = InlinedReferences::bracketKeys($children, $definitions, $context);
        $children = $context->referenceAttrs->restoreUnheld($children, $definitions);
        $context->footnotes = $context->referenceAttrs->restoreUnheld($context->footnotes, $definitions);
        $children = array_merge($children, $definitions, $context->footnotes);
        ReferenceForms::spell($children, $context, $sourceForms);
        if ($finish !== null) {
            $children = $finish($children);
        }
        $children = self::fillEmptyNotes($children);
        $texts = [];
        self::shareTexts($children, $texts);
        unset($texts);
        // The DOM is done with. Its parent links are cycles, so it is collected before the tree is decoded.
        unset($root, $reader, $child);
        $context->joinedValues = [];
        gc_collect_cycles();
        HeapPages::release(self::FREED);
        $document = ['type' => 'document', 'astVersion' => AstVersion::CURRENT, 'children' => $children];
        if ($context->rootLang !== null) {
            $document['lang'] = $context->rootLang;
        }
        if ($context->rootDir !== null) {
            $document['dir'] = $context->rootDir;
        }
        if (TreeDepth::exceeds($document)) {
            throw new ImportInputError('The input exceeds the nesting limits of a tree (C2-A-171)');
        }
        $diagnostics = $context->diagnostics;
        // C2-M-074: the writer's loss entries follow the importer's.
        $readsSupplied = self::readsBack($html, $document, $context);
        // The writer reads node kinds as cases; converted in place, the long tree is not copied.
        unset($children);
        (new Kinds())->convert($document);
        $written = Writer::writeWithDiagnostics($document, readsSupplied: $readsSupplied);
        $source = $written->source;
        $losses = new ImportLossDedupe($written->diagnostics);
        $losses->append(self::abbreviationLosses($document, $context->abbreviations));
        $losses->append((new CaptionRoles($context->captionRole))->take($document));
        $losses->append((new AutolinkLosses($context->autolink))->find($document));
        $diagnostics = array_merge($diagnostics, $losses->all());
        unset($written);
        // The array and the Node tree are never held together: the tree is read from the JSON text alone.
        $json = self::encode($document);
        self::assess($assess, $json, $diagnostics);
        unset($document);
        $tree = null;
        if ($checksTree) {
            // Return the pages the arrays held, so the tree's nodes can take them.
            HeapPages::release(self::FREED);
            $tree = self::readJson($json);
        }
        if ($report !== null) {
            $diagnostics = $report($diagnostics);
        }
        $unallowed = array_values(array_filter(
            $diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss && !isset($opts->allowLosses[$d->code]),
        ));
        $hasRefusingLoss = Writer::refusing($unallowed) !== [];
        $hasUnallowedLoss = $unallowed !== [];
        [$diagnostics, $suppressed] = Cap::apply($diagnostics, $opts, true);
        if ($opts->strictLosses) {
            $diagnostics = array_map(self::strict(...), $diagnostics);
        }

        $result = new ImportResult($tree, [], $diagnostics, $source, $suppressed, $json, $hasRefusingLoss, $hasUnallowedLoss);

        return self::withRefusal($result, self::sourceRefusals($unallowed) !== []);
    }

    /**
     * C2-M-082, C2-T-006 with the C2-T-040 row, C2-T-079: under `strictLosses` a library import with an unallowed
     * loss, kept or only counted past `maxLosses`, refuses and returns no tree or source (carve#7720).
     *
     * @param \MarkupCarve\Carve\Import\ImportResult $result
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\RenderError
     *
     * @return \MarkupCarve\Carve\Import\ImportResult
     */
    public static function refuseStrictLosses(ImportResult $result, array $options): ImportResult
    {
        if (($options['strictLosses'] ?? false) !== true || !$result->hasUnallowedLoss) {
            return $result;
        }

        throw new RenderError(array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss,
        )));
    }

    private static function withRefusal(ImportResult $result, bool $refuses): ImportResult
    {
        self::$refusals ??= new WeakMap();
        self::$refusals[$result] = $refuses;

        return $result;
    }

    /**
     * Whether a loss refuses the source-only command line (C2-T-034), including one past the loss cap.
     */
    public static function refusesSource(ImportResult $result): bool
    {
        return self::$refusals[$result] ?? false;
    }

    /**
     * C2-T-034: the writer losses without the `lang` and `dir` of the document node, which never refuse an import.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function sourceRefusals(array $diagnostics): array
    {
        return array_values(array_filter(
            Writer::refusing($diagnostics),
            static fn (Diagnostic $d): bool => $d->code !== 'field-unspellable' || !in_array($d->path, ['/lang', '/dir'], true),
        ));
    }

    /**
     * C2-M-063: a note left without a block, including a backlink-only note, holds the paragraph of `[^1]: {%%}`.
     * Run this after the hub finishes so source formats may supply their own empty-note spelling.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    private static function fillEmptyNotes(array $children): array
    {
        foreach ($children as &$node) {
            if (($node['type'] ?? null) === 'footnote' && ($node['children'] ?? null) === []) {
                $node['children'] = [
                    [
                        'type' => 'paragraph',
                        'children' => [
                            ['type' => 'comment', 'form' => 'braced', 'value' => ''],
                        ],
                    ],
                ];
            }
        }
        unset($node);

        return $children;
    }

    /**
     * C2-M-082: an entry as an error; a construct assessment (carve#7059) is no loss and keeps its severity.
     */
    private static function strict(Diagnostic $d): Diagnostic
    {
        if ($d->channel === Channel::ImportAssessment) {
            return $d;
        }

        return new Diagnostic(
            $d->code,
            Severity::Error,
            $d->channel,
            $d->message,
            $d->path,
            $d->startOffset,
            $d->endOffset,
            $d->file,
            $d->foreignType,
        );
    }

    /**
     * @param \Closure(string, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>): void|null $assess
     * @param string $json
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function assess(?Closure $assess, string $json, array $diagnostics): void
    {
        if ($assess !== null) {
            $assess($json, $diagnostics);
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     */
    private static function validateImportOptions(array $options): void
    {
        if (array_key_exists('alignmentClasses', $options)) {
            throw new OptionError('option alignmentClasses: unavailable in 0.2; transform imported alignment in the host');
        }
        if (array_key_exists('maxDiagnostics', $options)) {
            throw new OptionError('option maxDiagnostics: use maxLosses instead');
        }
        Options::from($options);
    }

    /**
     * Validates the HTML-only caller budget apart from the generated spec options.
     *
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     */
    private static function nodeLimit(array &$options): ?int
    {
        if (!array_key_exists('maxNodes', $options)) {
            return null;
        }
        $limit = $options['maxNodes'];
        if (!is_int($limit) || $limit < 0) {
            throw new OptionError('option maxNodes: not a count');
        }
        unset($options['maxNodes']);

        return $limit;
    }

    /**
     * A prefix deeper than the tree allows, without parsing it: one caller budget at or below that depth is exceeded
     * whatever follows the prefix. With both budgets set, the walk decides which one the input exceeds first.
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     * @throws \MarkupCarve\Carve\Import\ImportLimitError
     */
    private static function refuseDeepPrefix(bool $budgeted, ?int $maxNodes, ?int $maxDepth): void
    {
        if (!$budgeted) {
            throw new ImportInputError('The input exceeds the nesting limits of a tree (C2-A-171)');
        }
        if ($maxNodes === null && $maxDepth !== null && $maxDepth <= Tables::BLOCK_DEPTH) {
            throw new ImportLimitError('depth');
        }
        if ($maxDepth === null && $maxNodes !== null && $maxNodes <= Tables::BLOCK_DEPTH) {
            throw new ImportLimitError();
        }
    }

    /**
     * The HTML-only caller depth budget (carve-js#5846): the deepest element nesting, the body's top level being 1.
     *
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     */
    private static function depthLimit(array &$options): ?int
    {
        if (!array_key_exists('maxDepth', $options)) {
            return null;
        }
        $limit = $options['maxDepth'];
        if (!is_int($limit) || $limit < 0) {
            throw new OptionError('option maxDepth: not a count');
        }
        unset($options['maxDepth']);

        return $limit;
    }

    /**
     * Gives equal short texts one shared array. The tree is a value, so a later change to one copies it; a paragraph
     * repeats the same spaces between its inline nodes thousands of times (carve-php#5722).
     *
     * @param array<mixed> $values
     * @param array<string, array<mixed>> $texts
     */
    private static function shareTexts(array &$values, array &$texts): void
    {
        // By key, not by value: a foreach copy of the list would make every write below copy the whole list.
        foreach (array_keys($values) as $key) {
            $value = $values[$key];
            if (!is_array($value)) {
                continue;
            }
            $text = $value['value'] ?? null;
            if (
                count($value) === 2 && array_key_first($value) === 'type' && $value['type'] === 'text'
                && is_string($text) && strlen($text) <= 32
            ) {
                $values[$key] = $texts[$text] ??= $value;

                continue;
            }
            // Taken out of the list, the value is its only holder and changes in place.
            $values[$key] = null;
            self::shareTexts($value, $texts);
            $values[$key] = $value;
        }
    }

    /**
     * A run of plain block openers at the start of the input is nested in every HTML parser.
     * Stop after that run; all other HTML shapes go through the parsed-tree checks.
     */
    private static function exceedsPlainBlockPrefix(string $html): bool
    {
        $length = strlen($html);
        $at = strspn($html, " \t\r\n");
        $depth = 0;
        while ($at < $length) {
            $found = false;
            foreach (self::PLAIN_BLOCK_OPENERS as $opener => $_) {
                if (substr_compare($html, $opener, $at, strlen($opener)) !== 0) {
                    continue;
                }
                $at += strlen($opener);
                $depth++;
                if ($depth > Tables::BLOCK_DEPTH) {
                    return true;
                }
                $at += strspn($html, " \t\r\n", $at);
                $found = true;

                break;
            }
            if (!$found) {
                break;
            }
        }

        return false;
    }

    /**
     * Refuse a proven over-deep flow before scanning locations or building a tree.
     * A host outside the safe flow set leaves the decision to the tree reader.
     */
    private static function exceedsForeignBlockDepth(HtmlNode $root): bool
    {
        $stack = [[$root, 0]];
        while ($stack !== []) {
            [$node, $depth] = array_pop($stack);
            if ($node->isElement()) {
                if (!isset(self::DEPTH_FLOW_HOSTS[$node->name]) || ($node->name === 'blockquote' && $node->attrs !== [])) {
                    continue;
                }
                $depth += isset(self::DEPTH_HTML_CONTAINERS[$node->name]) ? 1 : 0;
                if ($depth > Tables::BLOCK_DEPTH) {
                    return true;
                }
            }
            foreach ($node->children as $child) {
                $stack[] = [$child, $depth];
            }
        }

        return false;
    }

    /**
     * C2-M-001, C2-M-006: the tree passes the reader; one deeper than its limits is refused.
     *
     * @param array<string, mixed> $document
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function read(array $document): Node
    {
        if (TreeDepth::exceeds($document)) {
            throw new ImportInputError('The input exceeds the nesting limits of a tree (C2-A-171)');
        }

        return self::readJson(self::encode($document));
    }

    /**
     * @param array<mixed> $document
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     */
    private static function encode(array $document): string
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
    private static function readJson(string $json): Node
    {
        try {
            return TreeReader::read($json);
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

    private static function rootLanguage(HtmlNode $root, ImportContext $context): void
    {
        foreach ($root->children as $html) {
            if (!$html->isElement('html')) {
                continue;
            }
            $body = $html->firstElement('body');
            $lang = $body?->attr('lang') ?? $html->attr('lang');
            $dir = Attrs::dir($body?->attr('dir') ?? $html->attr('dir'));
            if ($lang !== null && $lang !== '') {
                $context->rootLang = $lang;
            }
            if ($dir !== null) {
                $context->rootDir = $dir;
            }
        }
    }

    /**
     * C2-M-004: fragment parsing ignores a literal body opener; its `lang` and `dir` still reach the document node and
     * its other attributes draw losses.
     */
    private static function fragmentWrapperAttributes(string $html, ImportContext $context): void
    {
        if (HtmlParser::isDocument($html) || preg_match('/<body[\s>]/i', $html, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return;
        }
        $values = HtmlParser::bodyAttributes($html) ?? self::bodyOpenerAttributes($html);
        $body = new HtmlNode(HtmlNode::ELEMENT, 'body');
        $body->sourceStart = $match[0][1];
        $body->sourceEnd = $body->sourceStart + strlen($match[0][0]);
        $body->contentStart = $body->sourceEnd;
        foreach ($values as $name => $value) {
            if ($name !== 'lang' && $name !== 'dir' && Attrs::dropped($name, $value) === null) {
                $context->report($body, 'import-attribute-dropped', 'Attribute ' . $name . ' of body dropped');
            }
        }
        if (($values['lang'] ?? '') !== '') {
            $context->rootLang = $values['lang'];
        }
        $dir = Attrs::dir($values['dir'] ?? null);
        if ($dir !== null) {
            $context->rootDir = $dir;
        }
    }

    /**
     * The attributes of the body openers outside comments and raw text, for the libxml parser, which has no document
     * body; as in HTML5, a later opener adds only the attributes the earlier ones lack.
     *
     * @return array<string, string>
     */
    private static function bodyOpenerAttributes(string $html): array
    {
        $html = (string)preg_replace('/<!--.*?(?:-->|$)|<(script|style|textarea|title)\b.*?(?:<\/\1\s*>|$)/is', '', $html);
        preg_match_all('/<body\b([^>]*)>/i', $html, $openers);
        $values = [];
        foreach ($openers[1] as $opener) {
            preg_match_all('/([A-Za-z_:][A-Za-z0-9_:.-]*)\s*=\s*("[^"]*"|\x27[^\x27]*\x27|[^\s>]+)/', $opener, $found, PREG_SET_ORDER);
            foreach ($found as [, $name, $value]) {
                $values[strtolower($name)] ??= html_entity_decode(trim($value, '"\''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $values;
    }

    /**
     * C2-M-052, C2-M-054: every attribute the tree cannot keep, once; markup inside code and math is dropped unread.
     */
    private static function audit(HtmlNode $node, ImportContext $context): void
    {
        if (!$node->isElement() || self::silent($node)) {
            return;
        }
        foreach ($node->attrs as $name => $value) {
            $reason = Attrs::dropped((string)$name, $value);
            if ($reason !== null) {
                $context->report($node, 'import-attribute-dropped', 'Attribute ' . $name . ' dropped: ' . $reason);
            }
        }
        if (in_array($node->name, ['math', 'pre', 'code'], true)) {
            return;
        }
        foreach ($node->children as $child) {
            self::audit($child, $context);
        }
    }

    /**
     * Whether the writer reads the import back, as carve-js does for every write: only where a quoted container title
     * can spell a quote or a backslash, or a line of an alt text opens a list item, since the other importer trees read
     * back as written and a read-back costs a parse.
     *
     * @param string $html
     * @param array<string, mixed> $document
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    private static function readsBack(string $html, array $document, ImportContext $context): bool
    {
        if ($context->altMarker) {
            return true;
        }
        if (strlen($html) > self::READ_BACK_BYTES) {
            return false;
        }
        /** @var array<array<string, mixed>> $pending */
        $pending = [$document];
        while (($node = array_pop($pending)) !== null) {
            $type = $node['type'] ?? null;
            if (is_string($type) && isset(self::QUOTED_TITLES[$type]) && self::quotesInTitle($node['title'] ?? null)) {
                return true;
            }
            $children = $node['children'] ?? null;
            foreach (is_array($children) ? $children : [] as $child) {
                if (is_array($child) && isset($child['children'])) {
                    $pending[] = $child;
                }
            }
        }

        return false;
    }

    /**
     * C2-W-040: a title spells a quote or a backslash only from a string holding one, a tooltip or an attribute value.
     */
    private static function quotesInTitle(mixed $title): bool
    {
        if (!is_array($title) || $title === []) {
            return false;
        }

        return preg_match('/\\\\["\\\\]|"(?:tooltip|keyValues)":/', (string)json_encode($title)) === 1;
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, array<string, mixed>> $abbreviations
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function abbreviationLosses(array $document, array $abbreviations): array
    {
        // Checked here so a document that cannot need the class does not compile it.
        return $abbreviations === [] ? [] : AbbreviationLosses::find($document, $abbreviations);
    }

    /**
     * The elements that never reach the tree as elements, with their content: their attributes give no entry (C2-M-066).
     */
    private static function silent(HtmlNode $node): bool
    {
        $kind = Elements::treatment($node);

        return $kind === 'drop' || $kind === 'raw' || Elements::isRawSpan($node) || $node->name === 'input';
    }

    /**
     * C2-H-191, C2-H-198: the rebuilt definitions; none for a key whose first `<a>` links `#ID` where the heading lookup
     * of the key finds that heading in the imported tree, which is resolved without those definitions to see.
     *
     * @param-out array<array<string, mixed>> $children
     *
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    private static function rebuilt(ImportContext $context, array &$children): array
    {
        $all = array_values($context->definitions);
        if ($context->anchorKeys === []) {
            return $all;
        }
        $others = array_values(array_filter($all, static fn (array $d): bool => !isset($context->anchorKeys[J::str($d, 'key')])));
        $probe = array_merge($children, $others, $context->footnotes);
        if ($context->referenceForms !== []) {
            ReferenceForms::strip($probe);
        }
        if ($context->referenceAttrs->recorded()) {
            $context->referenceAttrs->strip($probe);
        }
        $probe = self::read(['type' => 'document', 'astVersion' => AstVersion::CURRENT, 'children' => $probe]);
        Resolver::resolve($probe, null, Options::from([]));
        $found = [];
        $pending = [$probe];
        while ($pending !== []) {
            $node = array_pop($pending);
            $key = $node->f['key'] ?? null;
            if ($node->type === 'link' && is_string($key) && isset($context->anchorKeys[$key]) && !array_key_exists($key, $found)) {
                $found[$key] = $node->f['href'] ?? null;
            }
            foreach (array_reverse(self::slots($node)) as $child) {
                $pending[] = $child;
            }
        }

        $kept = array_values(array_filter($all, static fn (array $d): bool => !isset($context->anchorKeys[J::str($d, 'key')])
            || ($found[J::str($d, 'key')] ?? null) !== $d['href']));

        return Destinations::spellAnchors($children, $kept, $context);
    }

    /**
     * The child nodes of every slot of a node, in document order.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function slots(Node $node): array
    {
        $out = $node->children ?? [];
        foreach ($node->f as $value) {
            if ($value instanceof Node) {
                $out[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof Node) {
                        $out[] = $item;
                    }
                }
            }
        }

        return $out;
    }
}
