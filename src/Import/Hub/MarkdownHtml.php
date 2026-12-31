<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Extension\Footnote\Node\FootnoteBackref;
use League\CommonMark\Extension\Footnote\Node\FootnoteContainer;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Extension\TaskList\TaskListItemMarkerRenderer;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Reference\ReferenceMapInterface;
use League\CommonMark\Renderer\HtmlRenderer;
use MarkupCarve\Carve\Generated\Tables;

/**
 * Markdown (CommonMark 0.31) and GFM to HTML with `league/commonmark`, with the hub's carriers for raw HTML, math,
 * container directives and frontmatter.
 *
 * @internal
 */
final class MarkdownHtml
{
    /**
     * @var int
     */
    private const PRIORITY = 100;

    /**
     * Before the library's code span parser.
     *
     * @var int
     */
    private const CODE_PRIORITY = 151;

    /**
     * @var int
     */
    private const UNCOUNTED_LEVELS = 8;

    /**
     * The library's task list priority, below the footnote reference parsers.
     *
     * @var int
     */
    private const TASK_PRIORITY = 35;

    /**
     * Convert Markdown with definitions shared from the containing document when this is nested dialect content.
     *
     * @phpstan-param array<string, string> $footnoteLabels
     */
    public static function html(
        string $input,
        bool $gfm,
        Sink $sink,
        bool $math = false,
        bool $highlight = false,
        bool $superscript = false,
        bool $fencedDivs = false,
        bool $attributes = false,
        bool $inlineFootnotes = false,
        bool $abbreviations = false,
        ?ReferenceMapInterface $references = null,
        array $footnoteLabels = [],
        ?GfmReferences $outerReferences = null,
    ): string {
        $original = $input;
        $input = self::frontmatter($input, $sink);
        $sink->markdownBody = $input;
        $assessments = self::assessments($gfm, $original, $input, $sink);
        $foldedLines = null;
        if ($gfm && $abbreviations) {
            $folded = GfmAbbreviationCodeFold::fold($input, $foldedLines);
            $input = GfmAbbreviationFollowers::protect((new GfmAbbreviationSpans())->protect($folded));
        }
        $input = self::protectDefinitionFollowers($input);
        if ($gfm) {
            $input = GfmTableFootnotePipes::protect($input, $sink);
        }
        $probe = fn (string $probe): array => self::probe($probe, $gfm, $math, $highlight, $superscript, $references, $footnoteLabels);
        $titles = TitleEscapes::protect($input, $probe);
        $environment = self::environment(
            $titles ?? $input,
            $gfm,
            $sink,
            $math,
            $highlight,
            $superscript,
            $assessments,
            $fencedDivs,
            $attributes,
            $inlineFootnotes,
            $abbreviations,
            $references,
            $footnoteLabels,
            $outerReferences,
        );
        if (str_contains($input, '```') || str_contains($input, '~~~')) {
            $lineBase = (int)preg_match_all('/\r\n?|\n/', substr($original, 0, strlen($original) - strlen($sink->markdownBody)));
            $fences = new FenceMetaLosses($sink, $lineBase, $foldedLines);
            $environment->addEventListener(DocumentParsedEvent::class, [$fences, 'onDocumentParsed'], PHP_INT_MAX - 2);
        }
        if ($titles !== null) {
            $input = $titles;
            $environment->addEventListener(
                DocumentParsedEvent::class,
                fn (DocumentParsedEvent $event) => TitleEscapes::restore($event, $probe),
                PHP_INT_MAX - 1,
            );
        }
        $html = self::convert($environment, $input, $assessments, $sink);

        if (!$abbreviations) {
            return $html;
        }

        return GfmAbbreviations::hoistDefinitions(GfmAbbreviationRenderer::normalizePending($html, $sink->references));
    }

    /**
     * @phpstan-param array<string, string> $footnoteLabels
     *
     * @return array{\League\CommonMark\Node\Block\Document, \Closure(): string} The document, and a call that
     *   renders it with its raw content.
     */
    private static function probe(
        string $input,
        bool $gfm,
        bool $math,
        bool $highlight,
        bool $superscript,
        ?ReferenceMapInterface $references = null,
        array $footnoteLabels = [],
    ): array {
        $sink = new Sink($input);
        $environment = self::environment(
            $input,
            $gfm,
            $sink,
            $math,
            $highlight,
            $superscript,
            null,
            references: $references,
            footnoteLabels: $footnoteLabels,
        );
        $document = (new TrailingFormFeeds($gfm))->parser($environment, $input)->parse($input);

        return [
            $document,
            fn (): string => (new HtmlRenderer($environment))->renderDocument($document)
                . implode('', $sink->raw->values()),
        ];
    }

    /**
     * Build the converter with the outer document's reference and footnote definitions.
     *
     * @phpstan-param array<string, string> $footnoteLabels
     */
    private static function environment(
        string $input,
        bool $gfm,
        Sink $sink,
        bool $math,
        bool $highlight,
        bool $superscript,
        ?GfmAssessments $assessments,
        bool $fencedDivs = false,
        bool $attributes = false,
        bool $inlineFootnotes = false,
        bool $abbreviations = false,
        ?ReferenceMapInterface $references = null,
        array $footnoteLabels = [],
        ?GfmReferences $outerReferences = null,
    ): Environment {
        $maxNesting = Tables::BLOCK_DEPTH + self::UNCOUNTED_LEVELS;
        $environment = new Environment([
            // league/commonmark opens a run of containers on one line in quadratic time (8,000 `> - ` took 5 s). A tree
            // past BLOCK_DEPTH containers is refused anyway (C2-A-171); the margin covers the levels that count none
            // (table section, row and cell, paragraph, footnote container).
            'max_nesting_level' => $maxNesting,
            'html_input' => 'allow',
            'allow_unsafe_links' => true,
            ...($gfm ? ['footnote' => ['container_add_hr' => false, 'enable_inline_footnotes' => false]] : []),
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        self::addSharedReferences($environment, $references, $outerReferences);
        $footnotes = new FootnoteRefParser($footnoteLabels);
        $gfmReferences = str_contains($input, ']:') ? new GfmReferences($sink, $input) : null;
        self::addDialect(
            $environment,
            $gfm,
            $math,
            $highlight,
            $superscript,
            $fencedDivs,
            $attributes,
            $inlineFootnotes,
            $footnotes,
            $gfmReferences,
            $sink->dialect,
        );
        $controls = preg_match(ParenRuns::CONTROL, $input) === 1;
        $dotless = (new DotlessLabels())->register($environment, $input);
        $environment->addInlineParser(new InlineLinkParser($gfm, $controls, $assessments, $gfmReferences, $dotless), self::PRIORITY);
        if ($gfmReferences !== null) {
            $environment->addEventListener(DocumentPreParsedEvent::class, [$gfmReferences, 'onDocumentPreParsed']);
            // Before the footnote numbering, which adds its own references to the map.
            $environment->addEventListener(DocumentParsedEvent::class, [$gfmReferences, 'onDocumentParsedEarly'], 21);
            $environment->addEventListener(DocumentParsedEvent::class, [$gfmReferences, 'onDocumentParsed'], -10);
        }
        (new OptInDialect())->register($environment, $highlight, $superscript, self::PRIORITY);
        $chains = $gfm ? new CappedQuoteChains() : null;
        if ($chains !== null) {
            $environment->addEventListener(DocumentParsedEvent::class, [$chains, 'apply']);
        }
        $budget = new InlineBudgetParser($environment, $maxNesting, $gfm, $chains);
        $environment->addBlockStartParser($budget, PHP_INT_MAX);
        $environment->addInlineParser(new AngleAutolinkParser(), self::PRIORITY);
        if (str_contains($input, '`')) {
            $environment->addInlineParser(new CodeSpanParser($assessments), self::CODE_PRIORITY);
        }
        self::addImageAltText($environment, $gfm, $input);
        // GFM without the tag filter: raw HTML stays raw in the tree, and the render decides what reaches the output.
        if ($gfm) {
            $environment->addExtension(new AutolinkExtension());
            if (str_contains($input, '@')) {
                $emails = new GfmTextEmails();
                $environment->addInlineParser($emails, self::PRIORITY + 1);
                $environment->addEventListener(DocumentParsedEvent::class, [$emails, 'onDocumentParsed'], self::PRIORITY - 1);
            }
            self::addControlUrl($environment, $input);
            $environment->addInlineParser(new GfmUrlParser(), self::PRIORITY);
            $environment->addExtension(new StrikethroughExtension());
            $environment->addInlineParser(new StrikeFlankDelimiterParser(), self::PRIORITY);
            $environment->addExtension(new BudgetTableExtension($budget));
            $environment->addInlineParser(new TaskMarkerParser(), self::TASK_PRIORITY);
            $environment->addRenderer(TaskListItemMarker::class, new TaskListItemMarkerRenderer());
            $environment->addExtension(new GfmFootnoteExtension($footnoteLabels));
            self::addAbbreviationParser($environment, $abbreviations);
            $environment->addBlockStartParser(new FootnoteStartParser(), self::PRIORITY);
            if (str_contains($input, '[!')) {
                $environment->addEventListener(DocumentParsedEvent::class, [new AlertQuotes($input), 'onDocumentParsed']);
            }
            $environment->addInlineParser($footnotes, self::PRIORITY);
            $environment->addEventListener(DocumentPreParsedEvent::class, [$footnotes, 'onDocumentPreParsed']);
            $footnotes = new FootnoteRenderer($sink);
            foreach ([FootnoteRef::class, FootnoteBackref::class, Footnote::class, FootnoteContainer::class] as $class) {
                $environment->addRenderer($class, $footnotes, self::PRIORITY);
            }
        }
        if ($gfm && str_contains($input, '[^')) {
            $environment->addRenderer(Paragraph::class, new NoteParagraphs(), self::PRIORITY);
        }
        if (!$gfm) {
            self::addAbbreviationParser($environment, $abbreviations);
        }
        self::addAbbreviationParagraphs($environment, $abbreviations, $input);
        $tags = null;
        if ($gfm && str_contains($input, '<')) {
            $tags = new GfmSemanticTags();
            $environment->addEventListener(DocumentParsedEvent::class, [$tags, 'onDocumentParsed']);
        }
        $raw = new RawHtmlRenderer($sink, $assessments, $tags);
        $environment->addRenderer(FencedCode::class, new FenceLineOptionsRenderer(), self::PRIORITY);
        $environment->addRenderer(HtmlBlock::class, $raw, self::PRIORITY);
        $environment->addRenderer(HtmlInline::class, $raw, self::PRIORITY);
        if ($math) {
            $indents = new SourceIndents();
            $environment->addEventListener(DocumentPreParsedEvent::class, [$indents, 'onDocumentPreParsed']);
            $environment->addBlockStartParser($indents, PHP_INT_MAX);
            $environment->addInlineParser(new MathInlineParser($indents), self::PRIORITY);
            $environment->addRenderer(Math::class, new MathRenderer());
        }
        $environment->addBlockStartParser(new DirectiveParser(), self::PRIORITY);
        $directives = new DirectiveRenderer();
        $environment->addRenderer(Directive::class, $directives);
        $environment->addRenderer(DirectiveLabel::class, $directives);

        return $environment;
    }

    private static function addImageAltText(Environment $environment, bool $gfm, string $input): void
    {
        if (str_contains($input, '![') && ($gfm || str_contains($input, '<'))) {
            // After the orphan pass and before the numbering.
            $environment->addEventListener(DocumentParsedEvent::class, [ImageAltText::class, 'onDocumentParsed'], 25);
        }
    }

    private static function addControlUrl(Environment $environment, string $input): void
    {
        if (preg_match('/https?:\/\/[\x01-\x08\x0e-\x1f]/i', $input) === 1) {
            $environment->addInlineParser(new GfmControlUrlParser(), self::PRIORITY + 1);
        }
    }

    private static function addSharedReferences(
        Environment $environment,
        ?ReferenceMapInterface $references,
        ?GfmReferences $outerReferences,
    ): void {
        if ($references === null) {
            return;
        }
        $environment->addEventListener(
            DocumentPreParsedEvent::class,
            static function (DocumentPreParsedEvent $event) use ($references): void {
                $map = $event->getDocument()->getReferenceMap();
                foreach ($references as $reference) {
                    if (!$map->contains($reference->getLabel())) {
                        $map->add($reference);
                    }
                }
            },
            PHP_INT_MAX,
        );
        $environment->addEventListener(
            DocumentParsedEvent::class,
            static function (DocumentParsedEvent $event) use ($outerReferences): void {
                GfmReferences::markNested($event, $outerReferences);
            },
            -11,
        );
    }

    private static function addDialect(
        Environment $environment,
        bool $gfm,
        bool $math,
        bool $highlight,
        bool $superscript,
        bool $fencedDivs,
        bool $attributes,
        bool $inlineFootnotes,
        FootnoteRefParser $footnotes,
        ?GfmReferences $references,
        MarkdownDialect $dialect,
    ): void {
        if ($fencedDivs) {
            $environment->addBlockStartParser(new MarkdownDialectFenceParser(), self::PRIORITY);
            $environment->addRenderer(MarkdownDialectFence::class, new MarkdownDialectRenderer());
        }
        if ($attributes) {
            $environment->addBlockStartParser(new MarkdownDialectAttributeLineParser($dialect), self::PRIORITY);
            $environment->addRenderer(MarkdownDialectAttributeLine::class, new MarkdownDialectRenderer());
        }
        if ($attributes || $inlineFootnotes) {
            $environment->addEventListener(DocumentParsedEvent::class, [ImageAltText::class, 'onDialectParsed'], 26);
            $environment->addInlineParser(
                new MarkdownDialectInlineParser(
                    $gfm,
                    $attributes,
                    $inlineFootnotes,
                    $math,
                    $highlight,
                    $superscript,
                    $footnotes,
                    $references,
                    $dialect,
                ),
                self::PRIORITY,
            );
            $environment->addRenderer(MarkdownDialectInline::class, new MarkdownDialectRenderer());
        }
    }

    private static function addAbbreviationParser(Environment $environment, bool $abbreviations): void
    {
        if ($abbreviations) {
            $environment->addBlockStartParser(new GfmAbbreviationParser(), self::PRIORITY);
            $environment->addRenderer(GfmAbbreviation::class, new GfmAbbreviationRenderer());
        }
    }

    private static function addAbbreviationParagraphs(Environment $environment, bool $abbreviations, string $input): void
    {
        if ($abbreviations && str_contains($input, '*[')) {
            $environment->addEventListener(DocumentParsedEvent::class, [GfmAbbreviationParagraphs::class, 'onDocumentParsed']);
        }
    }

    /**
     * The construct reader of a GFM import (carve#7059), its lines counted from the input before the frontmatter.
     */
    private static function assessments(bool $gfm, string $original, string $input, Sink $sink): ?GfmAssessments
    {
        if (!$gfm) {
            return null;
        }
        $frontmatter = null;
        if ($sink->frontmatterFormat !== null) {
            $frontmatter = str_starts_with(ltrim($original, "\u{FEFF}"), '+++') ? 'toml' : 'yaml';
        }

        $lines = preg_match_all('/\r\n?|\n/', substr($original, 0, strlen($original) - strlen($input)));

        return new GfmAssessments($input, (int)$lines, $frontmatter);
    }

    private static function convert(Environment $environment, string $input, ?GfmAssessments $assessments, Sink $sink): string
    {
        if ($assessments === null) {
            $document = (new TrailingFormFeeds(false))->parser($environment, $input)->parse($input);

            return (string)(new HtmlRenderer($environment))->renderDocument($document);
        }
        // Before the footnote passes, which drop and move definitions the input still holds.
        $environment->addEventListener(DocumentParsedEvent::class, [$assessments, 'onDocumentParsed'], 35);
        $parser = (new TrailingFormFeeds(true))->parser($environment, $input);
        $assessments->attach($parser);
        $html = (string)(new HtmlRenderer($environment))->renderDocument($parser->parse($input));
        $sink->assessments = $assessments->entries;

        return $html;
    }

    /**
     * CommonMark keeps a non-one ordered marker in a paragraph directly after a link definition.
     */
    private static function protectDefinitionFollowers(string $input): string
    {
        $lastDefinition = strrpos($input, ']:');
        if ($lastDefinition === false) {
            return $input;
        }

        $scanEnd = self::definitionScanEnd($input, $lastDefinition);
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', substr($input, 0, $scanEnd)) ?: [];
        $fence = null;
        $rawEnd = null;
        $ownerQuoteDepth = 0;
        $ownerListIndent = 0;
        foreach ($lines as $i => $line) {
            $body = rtrim($line, "\r\n");
            $quotePrefix = preg_match('/\A((?: {0,3}> ?)+)/', $body, $quote) === 1 ? $quote[1] : '';
            $visible = substr($body, strlen($quotePrefix));
            $quoteDepth = substr_count($quotePrefix, '>');
            if (self::leftContainer($fence, $rawEnd, $quoteDepth, strspn($visible, ' '), $ownerQuoteDepth, $ownerListIndent)) {
                $fence = null;
                $rawEnd = null;
            }
            [$blockVisible, $listIndent] = self::blockContent($visible);
            if ($fence === null && self::inRawBlock($blockVisible, $rawEnd)) {
                if ($rawEnd !== null) {
                    $ownerQuoteDepth = $quoteDepth;
                    $ownerListIndent = max($ownerListIndent, $listIndent);
                }

                continue;
            }
            if (self::inFence($blockVisible, $fence, $ownerQuoteDepth, $ownerListIndent, $quoteDepth, $listIndent)) {
                continue;
            }
            if ($fence !== null || !isset($lines[$i + 1]) || !str_contains($body, ']:')) {
                continue;
            }
            if (preg_match('/\A((?: {0,3}> ?)*)( {0,3})([-+*] |[0-9]{1,9}[.)] )?\[[^\]\r\n]+\]:[^\r\n]*\z/', $body, $definition) !== 1) {
                continue;
            }
            if (preg_match('/\A((?: {0,3}> ?)*)( *)([0-9]{1,9})([.)])(?=[ \t])/', $lines[$i + 1], $marker, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $quote = $definition[1];
            $indent = $definition[2];
            $list = $definition[3] ?? '';
            $spaces = strlen($marker[2][0]);
            if (!self::protectsMarker($quote, $indent, $list, $marker[1][0], $spaces, (int)$marker[3][0])) {
                continue;
            }
            $at = $marker[4][1];
            $lines[$i + 1] = substr_replace($lines[$i + 1], '\\', $at, 0);
        }

        return implode('', $lines) . substr($input, $scanEnd);
    }

    private static function definitionScanEnd(string $input, int $lastDefinition): int
    {
        if (preg_match('/\r\n|\r|\n/', $input, $break, PREG_OFFSET_CAPTURE, $lastDefinition) !== 1) {
            return strlen($input);
        }
        $next = $break[0][1] + strlen($break[0][0]);
        if (preg_match('/\G(?: {0,3}> ?)* *[0-9]{1,9}[.)](?=[ \t])/', $input, $marker, 0, $next) !== 1) {
            return $next;
        }

        return $next + strlen($marker[0]) + 1;
    }

    private static function rawBlockEnd(string $line): ?string
    {
        $head = ltrim($line, ' ');
        $head = preg_replace('/\A(?:[-+*] |[0-9]{1,9}[.)] )/', '', $head) ?? $head;
        if (!str_starts_with($head, '<')) {
            return null;
        }
        if (str_starts_with($head, '<!--')) {
            return '-->';
        }
        if (str_starts_with($head, '<![CDATA[')) {
            return ']]>';
        }
        if (str_starts_with($head, '<?')) {
            return '?>';
        }
        if (preg_match('/\A<(script|pre|style|textarea)(?:\s|>)/i', $head, $tag) === 1) {
            return '</' . strtolower($tag[1]) . '>';
        }

        return 'blank';
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function blockContent(string $line): array
    {
        if (preg_match('/\A( {0,3}(?:[-+*] |[0-9]{1,9}[.)] ))/', $line, $marker) !== 1) {
            return [$line, 0];
        }

        return [substr($line, strlen($marker[1])), strlen($marker[1])];
    }

    /**
     * @param array{0: string, 1: int}|null $fence
     * @param string|null $rawEnd
     * @param int $depth
     * @param int $indent
     * @param int $ownerDepth
     * @param int $ownerIndent
     */
    private static function leftContainer(
        ?array $fence,
        ?string $rawEnd,
        int $depth,
        int $indent,
        int $ownerDepth,
        int $ownerIndent,
    ): bool {
        return ($fence !== null || $rawEnd !== null)
            && ($depth < $ownerDepth || ($ownerIndent > 0 && $indent < $ownerIndent));
    }

    private static function inRawBlock(string $line, ?string &$end): bool
    {
        if ($end === null) {
            $end = self::rawBlockEnd($line);
        }
        if ($end === null) {
            return false;
        }
        if (self::endsRawBlock($line, $end)) {
            $end = null;
        }

        return true;
    }

    private static function endsRawBlock(string $line, string $end): bool
    {
        return $end === 'blank' ? trim($line) === '' : stripos($line, $end) !== false;
    }

    /**
     * @param string $line
     * @param array{0: string, 1: int}|null $fence
     * @param int $ownerQuoteDepth
     * @param int $ownerListIndent
     * @param int $quoteDepth
     * @param int $listIndent
     */
    private static function inFence(
        string $line,
        ?array &$fence,
        int &$ownerQuoteDepth,
        int &$ownerListIndent,
        int $quoteDepth,
        int $listIndent,
    ): bool {
        $run = self::fenceRun($line);
        if ($run === null) {
            return false;
        }
        if ($fence === null) {
            $fence = [$run[1][0], strlen($run[1])];
            $ownerQuoteDepth = $quoteDepth;
            $ownerListIndent = $listIndent;
        } elseif ($run[1][0] === $fence[0] && strlen($run[1]) >= $fence[1] && trim($run[2]) === '') {
            $fence = null;
        }

        return true;
    }

    private static function protectsMarker(
        string $quote,
        string $indent,
        string $list,
        string $nextQuote,
        int $spaces,
        int $number,
    ): bool {
        return $quote === $nextQuote && $number !== 1
            && ($list === '' ? $spaces <= 3 : $spaces >= strlen($indent . $list));
    }

    /**
     * @return array<int, string>|null
     */
    private static function fenceRun(string $line): ?array
    {
        $head = ltrim($line, ' ');
        if (!str_starts_with($head, '```') && !str_starts_with($head, '~~~')) {
            return null;
        }
        if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $run) !== 1) {
            return null;
        }

        return $run;
    }

    /**
     * YAML (`---`) or TOML (`+++`) frontmatter as `micromark-extension-frontmatter` reads it: fenced at the very start.
     * Its text is not HTML; the hub adds it to the tree after the import. micromark drops a leading U+FEFF before the
     * fence is matched (carve#6447).
     */
    private static function frontmatter(string $input, Sink $sink): string
    {
        $source = $input;
        if (str_starts_with($input, "\u{FEFF}")) {
            $input = substr($input, 3);
        }
        $typed = self::typedFrontmatter($input, $sink);
        if ($typed !== null) {
            return substr($input, $typed);
        }
        if (preg_match('/\A(---|\+\+\+)[ \t]*(?:\r\n|\r|\n)/', $input, $open) !== 1) {
            return $source;
        }
        $fence = preg_quote($open[1], '/');
        $start = strlen($open[0]);
        if (preg_match('/(?:\A|\r\n|\r|\n)' . $fence . '[ \t]*(?:\r\n|\r|\n|\z)/', $input, $close, PREG_OFFSET_CAPTURE, $start - 1) !== 1) {
            return $source;
        }
        $at = (int)$close[0][1];
        $lines = $at < $start ? [] : (preg_split('/\r\n|\r|\n/', substr($input, $start, $at - $start)) ?: []);
        // A bare `---` also starts a CommonMark thematic break. Only a mapping-shaped body makes it metadata (#2799).
        if ($open[1] === '---' && !self::bareFrontmatterIsMapping($lines)) {
            return $source;
        }
        $sink->frontmatterFormat = $open[1] === '---' ? 'yaml' : 'toml';
        $sink->frontmatter = $lines === [] ? '' : implode("\n", $lines) . "\n";

        return substr($input, $at + strlen($close[0][0]));
    }

    /**
     * The three typed openers supported by 0.1 Markdown import, closed by a bare `---`.
     */
    private static function typedFrontmatter(string $input, Sink $sink): ?int
    {
        $typed = '/\A--- ?(yaml|toml|json)[ \t]*(?:\r\n|\r|\n)((?:[^\r\n]*(?:\r\n|\r|\n))*?)---[ \t]*(?:\r\n|\r|\n|\z)/';
        if (preg_match($typed, $input, $match) !== 1) {
            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', $match[2]) ?: [];
        array_pop($lines);
        $sink->frontmatterFormat = $match[1];
        $sink->frontmatter = $lines === [] ? '' : implode("\n", $lines) . "\n";

        return strlen($match[0]);
    }

    /**
     * The #2799 shape test: the first nonblank, noncomment line needs a YAML key at column zero.
     *
     * @param array<int, string> $lines
     */
    private static function bareFrontmatterIsMapping(array $lines): bool
    {
        foreach ($lines as $line) {
            if (trim($line) === '' || preg_match('/^[ \t]*#/', $line) === 1) {
                continue;
            }

            return preg_match('/^(?:"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\']|\'\')*+\'|[^\s\-\[\{"\'#:][^:]*):(?:[ \t]|$)/', $line) === 1;
        }

        return false;
    }
}
