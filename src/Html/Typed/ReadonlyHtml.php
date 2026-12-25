<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\ClaimLog;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\CoreLayout;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\RenderLoss;
use MarkupCarve\Carve\Html\SimpleParagraph;
use MarkupCarve\Carve\Json\ParseOrigin;
use MarkupCarve\Carve\Json\TypedDepth;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\ParseResult;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Snippet\Expander;
use WeakMap;

/**
 * The HTML of an unchanged `parse()` result whose heading ids the options resolve alike, read from its readonly nodes,
 * and the HTML of Carve source through the typed parse (carve-php#6691, ruling A).
 *
 * @internal
 */
final class ReadonlyHtml
{
    private ?ClaimReplay $claimReplay = null;

    /**
     * @var (\Closure(\MarkupCarve\Carve\Ast\Node\Document): void)|null
     */
    private ?Closure $assess = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $input
     * @param \MarkupCarve\Carve\Options|null $options
     * @param bool $lossless Null for a render with a loss too, for a caller that reports losses.
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host `xhtml` and `stripAuthoredStyle`, which the
     *   shared attribute writer and the readonly writers read.
     *
     * @return string|null Null for the engine path.
     */
    public function of(Document $input, ?TypedOptions $options, bool $lossless, ?PhpRender $host = null): ?string
    {
        $origin = TypedSources::origin($input);
        if ($origin?->headingIds === null) {
            return null;
        }
        $opts = $this->options($options, $host);
        $this->refuseTooLong($origin->source, $opts);

        return $this->resolvedAlike($opts, $origin, $input)
            ? (new TypedHtmlRenderer($opts))->render($input, $origin->includes, $lossless, $origin->ownLines, $origin->snippets)
            : null;
    }

    /**
     * `render()` of a tree from its readonly nodes; under `strictLosses` a counted loss refuses the render (C2-H-130).
     *
     * @return string|null Null for the engine path.
     */
    public function html(Document $input, ?TypedOptions $options, ?PhpRender $host = null): ?string
    {
        $result = $this->rendered($input, $this->options($options, $host), false);

        return $result?->html;
    }

    /**
     * `renderWithDiagnostics()` of a tree from its readonly nodes: a tree has no parse entries, only its losses.
     *
     * @return \MarkupCarve\Carve\RenderResult|null Null for the engine path.
     */
    public function result(Document $input, ?TypedOptions $options, ?PhpRender $host = null): ?RenderResult
    {
        return $this->rendered($input, $this->options($options, $host), true);
    }

    /**
     * `renderWithDiagnostics()` of a tree whose document transforms the caller ran: `$entries` come before the losses.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $input
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed
     *
     * @return \MarkupCarve\Carve\RenderResult|null Null for the engine path.
     */
    public function transformedTree(Document $input, Options $opts, array $entries, int $suppressed): ?RenderResult
    {
        return $this->rendered($input, $opts, true, $entries, $suppressed, true);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $input
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $diagnostics
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The entries before the losses.
     * @param int $suppressed The count of the entries dropped before.
     * @param bool $transformsRun
     */
    private function rendered(
        Document $input,
        Options $opts,
        bool $diagnostics,
        array $entries = [],
        int $suppressed = 0,
        bool $transformsRun = false,
    ): ?RenderResult {
        $origin = TypedSources::origin($input);
        if ($origin === null) {
            return $this->unparsed($input, $opts, $diagnostics, $entries, $suppressed, $transformsRun);
        }
        $this->refuseTooLong($origin->source, $opts);
        if (!$this->resolvedAlike($opts, $origin, $input)) {
            // A parse the options resolve otherwise is resolved again, as a tree without a parse is (C2-A-188).
            // C2-H-062: the own lines of its captioned blocks stay those of the parse.
            $ownLines = $opts->sourceLines ? $origin->ownLines?->along($input) : null;

            return $origin->headingIds === null ? null
                : $this->unparsed($input, $opts, $diagnostics, $entries, $suppressed, $transformsRun, $origin->source, $ownLines);
        }
        $renderer = new TypedHtmlRenderer($opts, $transformsRun);
        $out = $renderer->renderLogged($input, $origin->includes, $diagnostics, $origin->ownLines, $origin->snippets);
        $renderer->release();
        if ($out === null && !$origin->includes) {
            [$input, $out] = $this->fromCopies($input, $opts, $origin->source === null, $diagnostics, $transformsRun) ?? [$input, null];
        }

        return $out === null ? null : $this->withLosses($input, $out, $opts, $origin->source, $diagnostics, $entries, $suppressed);
    }

    /**
     * The expanded view of a document whose definitions hold note marks and its render, resolved again as the engine
     * resolves the view it expands (TypedCopyView), or null. A loss on a copied node names the definition's node it
     * stands for, as the engine places it.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $treeCap The engine reads the document as a tree, whose budget the length of its JSON caps; below the
     *   floor of the budget that cap changes nothing.
     * @param bool $lossless The caller reports losses.
     * @param bool $transformsRun The caller ran the document transforms.
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Node\Document, 1: \MarkupCarve\Carve\Html\Typed\TypedRendered}|null
     */
    private function fromCopies(Document $doc, Options $opts, bool $treeCap, bool $lossless = false, bool $transformsRun = false): ?array
    {
        if ($treeCap && Expander::budgetFor(max(0, $doc->srcByteLength ?? 0)) !== Expander::budgetFor(0)) {
            return null;
        }
        $reports = $lossless || $opts->strictLosses;
        $copies = new TypedCopyView();
        $view = $copies->view($doc, $opts, $reports);
        if ($view === null || $copies->standIns === null) {
            return null;
        }
        try {
            $resolution = (new TypedViewResolver($opts, copyFiles: $copies->files))->resolve($view);
        } catch (UnsupportedNode) {
            return null;
        }
        $renderer = new TypedHtmlRenderer($opts, $transformsRun);
        $out = $renderer->renderLogged(
            $view,
            TypedSources::origin($doc)->includes ?? true,
            $reports,
            snippets: false,
            resolution: $resolution,
            copyCarriers: $copies->carriers,
        );
        $renderer->release();
        if ($out === null) {
            return null;
        }
        $standIns = $copies->standIns;
        $losses = array_map(static function (RenderLoss $loss) use ($standIns): RenderLoss {
            $authored = $loss->at === null ? null : $standIns->of($loss->at);

            return $authored instanceof TypedNode ? $loss->locatedAt($authored) : $loss;
        }, $out->losses);

        return [$view, new TypedRendered($out->html, $losses, $doc)];
    }

    /**
     * A tree with no parse behind it (`decodeTree()`, a host's tree): resolved again with the render options on its
     * readonly nodes (C2-A-188), as the engine resolves a copy. An expanded include, whose definitions resolve per file
     * (carve-php#6605), takes the engine path.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $input
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $diagnostics
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed
     * @param bool $transformsRun
     * @param string|null $source The source of a parse resolved again, for the ranges of its losses.
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines The own lines of that parse's captioned blocks.
     */
    private function unparsed(
        Document $input,
        Options $opts,
        bool $diagnostics,
        array $entries,
        int $suppressed,
        bool $transformsRun,
        ?string $source = null,
        ?OwnLines $ownLines = null,
    ): ?RenderResult {
        $renderer = new TypedHtmlRenderer($opts, $transformsRun);
        if (!$renderer->supports()) {
            return null;
        }
        try {
            if (!(new TypedDepth())->walkable($input)) {
                return null;
            }
            $resolution = (new TypedViewResolver($opts))->resolve($input);
        } catch (UnsupportedNode) {
            return null;
        }
        $out = $renderer->renderLogged($input, true, $diagnostics, $ownLines, resolution: $resolution);
        $renderer->release();
        if ($out === null) {
            [$input, $out] = $this->fromCopies($input, $opts, true, $diagnostics, $transformsRun) ?? [$input, null];
        }

        return $out === null ? null : $this->withLosses($input, $out, $opts, $source, $diagnostics, $entries, $suppressed);
    }

    /**
     * C2-H-163: a parse whose source is past the profile's length bound is refused on every render path.
     *
     * @throws \MarkupCarve\Carve\CarveInputError
     */
    private function refuseTooLong(?string $source, Options $opts): void
    {
        $max = Profile::maxLength($opts->profile);
        if ($max !== null && $source !== null && strlen($source) > $max) {
            throw new CarveInputError($opts->profile, $max);
        }
    }

    /**
     * The record of a render: the given entries, then the losses, capped once (C2-H-205); under `strictLosses` a
     * counted loss empties the HTML, or without entries refuses the render.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Html\Typed\TypedRendered $out
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param string|null $source
     * @param bool $diagnostics
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     */
    private function withLosses(
        Document $doc,
        TypedRendered $out,
        Options $opts,
        ?string $source,
        bool $diagnostics,
        array $entries,
        int $suppressed,
    ): RenderResult {
        $losses = new TypedRenderLosses($opts, $out->losses);
        $counted = $losses->counted($out->losses);
        $refused = $opts->strictLosses && $counted !== [];
        if (!$diagnostics) {
            return $refused ? throw new CarveRenderError() : new RenderResult($out->html, []);
        }
        if ($counted !== []) {
            [$entries, $capped] = Cap::apply([...$entries, ...$losses->diagnostics($doc, $counted, $source, $out->authored)], $opts, true);
            $suppressed += $capped;
        }

        return new RenderResult($refused ? '' : $out->html, $entries, $suppressed);
    }

    /**
     * The render of Carve source: the typed parse with the render options, then the readonly renderer. The record
     * holds the parse entries, then the losses; without `$lossless` it holds no entries.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Options|null $options
     * @param bool $lossless The caller reports losses.
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node\Document): void)|null $assess Reads the parsed tree before it
     *   renders (C2-T-075).
     *
     * @return \MarkupCarve\Carve\RenderResult|null Null for the engine path.
     */
    public function ofSource(
        string $source,
        ?TypedOptions $options,
        bool $lossless,
        ?PhpRender $host = null,
        ?Closure $assess = null,
    ): ?RenderResult {
        $this->assess = $assess;
        $opts = $this->options($options, $host);
        $this->refuseTooLong($source, $opts);
        $direct = $this->directSource($source, $options, $lossless, $host, $assess);
        if ($direct !== null) {
            return new RenderResult($direct, []);
        }

        return $this->sourceResult($source, $opts, $lossless);
    }

    /**
     * ofSource() for a lossy render that the engine has written, whose losses take their places from here.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $parseEntries Whether the caller reads the parse channel.
     *
     * @return \MarkupCarve\Carve\RenderResult|null Null where this render does not take the source, or would call host
     *   code a second time.
     */
    public function located(string $source, Options $opts, bool $parseEntries): ?RenderResult
    {
        return $this->callsHostBesideIncludes($opts) ? null : $this->sourceResult($source, $opts, true, $parseEntries);
    }

    private function sourceResult(string $source, Options $opts, bool $lossless, bool $parseEntries = true): ?RenderResult
    {
        $renderer = new TypedHtmlRenderer($opts);
        $claims = new ClaimLog();
        $parse = $this->sourceParse($opts, $source, claimLog: $claims);
        if (!$renderer->supports() || $parse === null) {
            return null;
        }
        // A host code block renderer reads the positions of the nodes it is handed. A reported loss names the range of
        // its node, and a render with host callbacks parses once (carve-php#6860), so its parse keeps positions.
        // A profile other than `full` reports a loss for nearly every document, which would parse again with them.
        $positions = $opts->sourceLines || $opts->typedCodeBlockRenderer !== null
            || ($lossless && ($this->callsHost($opts) || $opts->profile !== RenderProfile::Full));
        [$parsed, $out] = $this->parsedAndRendered($parse, $renderer, $source, $positions, $lossless);
        if ($out !== null && $out->losses !== [] && $lossless && !$positions) {
            [$parsed, $out] = $this->parsedAndRendered($parse, $renderer, $source, true, true);
        }
        $doc = $parsed->tree;
        if ($out === null) {
            [$parsed, $doc, $out] = $this->sourceCopies($parse, $parsed, $source, $opts, $lossless, $positions);
        }
        if ($out === null) {
            // The engine path parses again: the claims this parse made are replayed, not called twice.
            $this->claimReplay = $claims->replay;

            return null;
        }

        return $this->withLosses(
            $doc,
            $out,
            $opts,
            $source,
            $lossless,
            $parseEntries ? $parsed->diagnostics : [],
            $parseEntries ? $parsed->suppressedDiagnostics : 0,
        );
    }

    private function directSource(
        string $source,
        ?TypedOptions $options,
        bool $lossless,
        ?PhpRender $host,
        ?Closure $assess,
    ): ?string {
        if ($host !== null || $assess !== null || ($options !== null && !(new OptionsConverter($options))->isUnselected())) {
            return null;
        }
        $plain = !str_contains($source, '|') && !str_contains($source, "\n\n")
            ? (new SimpleParagraph())->render($source) : null;

        return $plain ?? ($lossless ? null : $this->directHtml($source));
    }

    /**
     * A final single paragraph space has no rendered meaning. Preserve CoreLayout's conservative input contract while
     * letting the default source route read that common spelling without constructing a tree.
     */
    private function directHtml(string $source): ?string
    {
        if (str_ends_with($source, ' ') && !str_ends_with($source, '  ')) {
            $lineStart = strrpos($source, "\n");
            $lastLine = substr($source, $lineStart === false ? 0 : $lineStart + 1);
            if ($lastLine !== '' && ctype_alpha($lastLine[0])) {
                $html = CoreLayout::render(substr($source, 0, -1));
                if ($html !== null) {
                    return $html;
                }
            }
        }

        return CoreLayout::render($source);
    }

    /**
     * The typed parse of a source render, or null when it does not read `$source`.
     *
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param string $source
     * @param \MarkupCarve\Carve\Extension\ClaimLog|null $claimLog Receives the claim calls of a parse that completes.
     */
    public function sourceParse(Options $opts, string $source, ?ClaimLog $claimLog = null): ?TypedParse
    {
        // A claim of the render writes plain text with the render's quotes, as the engine's claim pass does.
        $parse = new TypedParse(
            $opts,
            renderQuotes: $opts->smartTypography ? $opts->quotes : null,
            claimPositions: true,
            // C2-X-032: a host renderer sees the view the engine resolves at render, which the typed parse resolved
            // before the claims; a claim it would read keeps the engine path.
            slotCopies: $opts->hostRendered ? SlotCopies::Refused : SlotCopies::Resolved,
            claimLog: $claimLog,
        );
        // A social resolver takes the engine path at its node, which would run the claim transforms again.
        $resolves = $opts->resolveMention !== null || $opts->resolveTag !== null;

        return $resolves && $opts->extensions !== [] ? null : $parse;
    }

    /**
     * The own lines a source render collects for its captioned blocks, or null.
     */
    public function ownLines(Options $opts, bool $lossless): ?OwnLines
    {
        // A loss on the fence of a captioned claimed fence names its range below the attribute lines too.
        return $opts->sourceLines || $lossless && $opts->extensions !== [] ? new OwnLines() : null;
    }

    /**
     * `renderWithDiagnostics()` of a source parse with positions that a caller made with sourceParse(): `$entries`
     * stand for its parse entries, then the losses.
     *
     * @param \MarkupCarve\Carve\ParseResult $parsed
     * @param string $source
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed
     * @param bool $transformsRun The caller ran the document transforms.
     *
     * @return \MarkupCarve\Carve\RenderResult|null Null for the engine path.
     */
    public function ofParsed(
        ParseResult $parsed,
        string $source,
        Options $opts,
        ?OwnLines $ownLines,
        array $entries,
        int $suppressed,
        bool $transformsRun,
    ): ?RenderResult {
        $doc = $parsed->tree;
        $origin = TypedSources::origin($doc);
        $renderer = new TypedHtmlRenderer($opts, $transformsRun);
        $out = $renderer->renderLogged($doc, $origin->includes ?? true, true, $ownLines, $origin->snippets ?? true);
        $renderer->release();
        if ($out === null) {
            [$doc, $out] = $this->fromCopies($doc, $opts, false, true, $transformsRun) ?? [$doc, null];
        }

        return $out === null ? null : $this->withLosses($doc, $out, $opts, $source, true, $entries, $suppressed);
    }

    /**
     * The expanded view of a source render (fromCopies()); a view with losses is parsed again with positions when the
     * first parse had none, as the losses name source ranges.
     *
     * @return array{
     *     0: \MarkupCarve\Carve\ParseResult,
     *     1: \MarkupCarve\Carve\Ast\Node\Document,
     *     2: \MarkupCarve\Carve\Html\Typed\TypedRendered|null,
     * }
     */
    private function sourceCopies(
        TypedParse $parse,
        ParseResult $parsed,
        string $source,
        Options $opts,
        bool $lossless,
        bool $positions,
    ): array {
        [$doc, $out] = $this->fromCopies($parsed->tree, $opts, false, $lossless) ?? [$parsed->tree, null];
        if ($out !== null && $out->losses !== [] && $lossless && !$positions) {
            $parsed = $parse->parse($source, true);
            [$doc, $out] = $this->fromCopies($parsed->tree, $opts, false, true) ?? [$parsed->tree, null];
        }

        return [$parsed, $doc, $out];
    }

    /**
     * The transform calls of the last `ofSource()` that took the engine path after its claims ran, for that path.
     */
    public function claimReplay(): ?ClaimReplay
    {
        return $this->claimReplay;
    }

    /**
     * @return array{0: \MarkupCarve\Carve\ParseResult, 1: \MarkupCarve\Carve\Html\Typed\TypedRendered|null}
     */
    private function parsedAndRendered(
        TypedParse $parse,
        TypedHtmlRenderer $renderer,
        string $source,
        bool $positions,
        bool $lossless,
    ): array {
        $ownLines = $this->ownLines($renderer->o, $lossless);
        $parsed = $parse->parse($source, $positions, $ownLines, findings: $lossless);
        if ($this->assess !== null) {
            ($this->assess)($parsed->tree);
            $this->assess = null;
        }
        $origin = TypedSources::origin($parsed->tree);

        $out = $renderer->renderLogged($parsed->tree, $origin->includes ?? true, $lossless, $ownLines, $origin->snippets ?? true);
        $renderer->release();

        return [$parsed, $out];
    }

    /**
     * Whether the render options resolve a `parse()` result as its parse did: the same heading ids from the same quote
     * glyphs, and the default `symbols`, which a parse does not read, so caption numbers stay (C2-H-150, C2-B-208).
     */
    private function resolvedAlike(Options $opts, ParseOrigin $parsed, Document $doc): bool
    {
        if (
            $parsed->headingIds === null || $opts->headingIds !== $parsed->headingIds || $opts->symbols !== []
            || ($opts->smartTypography ? $opts->quotes : null) !== $parsed->quotes
        ) {
            return false;
        }
        if ($parsed->rendered === null) {
            return true;
        }
        $rendered = array_keys($opts->rendered);
        sort($rendered);
        $own = $parsed->rendered;
        sort($own);

        return $rendered === $own || !$this->resolvesInExtensions($doc);
    }

    /**
     * Whether an extension node holds a node whose resolved id, number or target depends on the view the resolve
     * walked (C2-X-032): the parse walked every extension node through its fallback.
     */
    private function resolvesInExtensions(Document $doc): bool
    {
        $inside = new WeakMap();
        try {
            foreach ((new NodeWalker($doc))->walk() as $node) {
                if (isset($inside[$node]) || !$node instanceof BlockExtension && !$node instanceof InlineExtension) {
                    continue;
                }
                foreach ((new NodeWalker($node))->walk() as $kid) {
                    $inside[$kid] = true;
                    if ($this->resolved($kid)) {
                        return true;
                    }
                }
            }
        } catch (InvalidArgumentException) {
            return true;
        }

        return false;
    }

    /**
     * The kinds `Resolver::listNode()` numbers, keys or records, as their view decides.
     */
    private function resolved(object $node): bool
    {
        return $node instanceof Heading || $node instanceof Caption || $node instanceof CaptionNumber
            || $node instanceof FootnoteRef || $node instanceof InlineFootnote || $node instanceof CitationGroup
            || $node instanceof Xref || $node instanceof FigureGroup || $node instanceof Table || $node instanceof Comment
            || $node instanceof Math && $node->numberPrefix !== null || $node instanceof Image && $node->longDescription !== null
            || $this->keyed($node);
    }

    /**
     * A node with a key, which the resolve looks up (a reference link resolves its href there).
     */
    private function keyed(object $node): bool
    {
        return ($node instanceof Link || $node instanceof Image) && $node->key !== null
            || $node instanceof Abbreviation || $node instanceof AbbreviationDef || $node instanceof Citation
            || $node instanceof CitationDefinition || $node instanceof Footnote || $node instanceof LinkReferenceDefinition;
    }

    /**
     * Whether a parse or render calls host code, which a replay would call again.
     */
    private function callsHost(Options $opts): bool
    {
        return $opts->includeResolver !== null || $this->callsHostBesideIncludes($opts);
    }

    private function callsHostBesideIncludes(Options $opts): bool
    {
        return $opts->extensions !== [] || $opts->codeBlockRenderer !== null
            || $opts->resolveMention !== null || $opts->resolveTag !== null || $opts->rendered !== [];
    }

    private function options(?TypedOptions $options, ?PhpRender $host): Options
    {
        $opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return $opts;
    }
}
