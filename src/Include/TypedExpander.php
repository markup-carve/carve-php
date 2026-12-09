<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedPositions;
use MarkupCarve\Carve\Block\TypedTreeSink;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\IncludeSite;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Diagnostics\TypedFindingOrigin;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Diagnostics\TypedIdSpan;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\TypedDefinitions;
use MarkupCarve\Carve\Utf8;
use SplObjectStorage;
use Throwable;

/**
 * Include expansion on the typed parse (C2-N-001 to C2-N-090): each directive's file is parsed by a typed sink that
 * stops before resolution, and its open blocks become the directive's children, so the whole document resolves once.
 *
 * @internal
 */
final class TypedExpander
{
    /**
     * Resolver error codes and the findings they report (C2-N-012).
     *
     * @var array<string, \MarkupCarve\Carve\Diagnostics\DiagnosticCode>
     */
    private const RESOLVER_ERRORS = [
        'outside_root' => DiagnosticCode::IncludeOutsideRoot,
        'not_found' => DiagnosticCode::IncludeNotFound,
        'unreadable' => DiagnosticCode::IncludeUnreadable,
        'non_text' => DiagnosticCode::IncludeNonText,
    ];

    private int $bytes = 0;

    private TypedFindings $findings;

    private TypedIncludeMessages $messages;

    /**
     * The include directive of each open include, by its handle.
     *
     * @var \SplObjectStorage<object, \MarkupCarve\Carve\Block\Frame>
     */
    private SplObjectStorage $frames;

    /**
     * Folded terms each file's parse sees: its own top-level definitions and those of the files including it.
     *
     * @var array<string, array<string, string>>
     */
    private array $abbreviations = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $linkKeys = [];

    /**
     * The text of each file read, by id.
     *
     * @var array<string, string>
     */
    public array $sources = [];

    /**
     * The parse of every included file, for the claim pass, which reads their div names and link keys.
     *
     * @var list<\MarkupCarve\Carve\Block\TypedTreeSink>
     */
    public array $sinks = [];

    public function __construct(private Options $options, private bool $positions, private HeadingIds $headingIds)
    {
        $this->frames = new SplObjectStorage();
        $this->messages = new TypedIncludeMessages($options->includeDepth, $options->includeBytes);
    }

    public function expand(TypedFrameBuilder $root, TypedTreeSink $sink): void
    {
        $this->findings = $sink->findings;
        $file = $this->options->includeFile;
        $this->abbreviations[$file ?? ''] = $sink->ownAbbreviations;
        $this->linkKeys[$file ?? ''] = $sink->ownLinkKeys;
        $this->register($sink);
        $site = new TypedIncludeSite($file, 0, $file === null ? [] : [$file => true], $sink->findings->origin, $sink->definitions());
        $this->walk($root->children, $site);
        (new TypedHeadingShift($this->findings))->apply($root->children);
    }

    private function register(TypedTreeSink $sink): void
    {
        foreach ($sink->includeFrames() as $frame) {
            if (is_object($frame->handle)) {
                $this->frames[$frame->handle] = $frame;
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Include\TypedIncludeSite $site
     */
    private function walk(array &$items, TypedIncludeSite $site): void
    {
        foreach ($items as $at => $item) {
            $frame = $this->frames[$item] ?? null;
            if ($frame === null) {
                if ($item instanceof TypedFrameBuilder) {
                    $this->walk($item->children, $site);
                }

                continue;
            }
            $builder = $item instanceof TypedFrameBuilder ? $item : new TypedFrameBuilder($frame, leaf: true, closed: $item);
            $items[$at] = $builder;
            $frame->handle = $builder;
            $this->one($builder, $frame, $site);
        }
    }

    private function one(TypedFrameBuilder $builder, Frame $frame, TypedIncludeSite $site): void
    {
        $node = $builder->closed;
        if (!$node instanceof IncludeNode) {
            return;
        }
        $cause = $this->before($frame, $node, $site->depth);
        if ($cause !== null) {
            $this->failure($cause, $builder, $node, $site);

            return;
        }
        $answer = $this->resolve($this->request($node, $site->from));
        if ($answer->failure !== null) {
            if ($answer->id !== null) {
                // C2-N-065 after the cycle test of rank 10: the file was over the budget.
                $builder->closed = $node = $node->withFile($answer->id);
                $code = isset($site->ancestors[$answer->id]) ? DiagnosticCode::IncludeCycle : DiagnosticCode::IncludeBudget;
                $this->failure($code, $builder, $node, $site);

                return;
            }
            $this->failure($answer->failure, $builder, $node, $site);

            return;
        }
        $this->read($builder, $node, $answer, $site);
    }

    private function read(TypedFrameBuilder $builder, IncludeNode $node, TypedIncludeAnswer $answer, TypedIncludeSite $site): void
    {
        $text = $answer->text;
        $id = (string)$answer->id;
        if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            $this->failure(DiagnosticCode::IncludeNonText, $builder, $node, $site);

            return;
        }
        $builder->closed = $node = $node->withFile($id);
        if (isset($site->ancestors[$id])) {
            $this->failure(DiagnosticCode::IncludeCycle, $builder, $node, $site);

            return;
        }
        if (strlen($text) > $this->options->includeBytes - $this->bytes) {
            $this->failure(DiagnosticCode::IncludeBudget, $builder, $node, $site);

            return;
        }
        $this->bytes += strlen($text);
        $this->sources[$id] = $text;
        $this->contents($builder, $node, new TypedIncludedFile($text, $id), $site);
    }

    private function contents(TypedFrameBuilder $builder, IncludeNode $node, TypedIncludedFile $file, TypedIncludeSite $site): void
    {
        $frame = $builder->frame();
        $options = $this->requestOptions($node);
        $table = $this->tableMode($frame, $node);
        [$selected, $offset, $error] = Selection::source($file->content, $options, $table);
        if ($error !== null) {
            $this->failure(DiagnosticCode::from($error), $builder, $node, $site);

            return;
        }
        $inner = $site->inner($file->id, $this->siteOf($builder, $site), $selected, $offset + $file->bom);
        $expansion = new TypedExpansion($file->id, $inner->scope, $inner->origin);
        if ($table) {
            $this->table($builder, $node, $file, $offset, $offset + strlen($selected), $site, $inner, $expansion);

            return;
        }
        if ($node->options?->code !== null) {
            $expansion->children = [$this->code($node, $selected, $offset + $file->bom, $file)];
            $expansion->copiesCaption = true;
        } elseif ($node->section !== null) {
            if (!$this->section($expansion, $node->section, $file, $inner, $site)) {
                $this->failure(DiagnosticCode::IncludeSection, $builder, $node, $site);

                return;
            }
        } else {
            $this->carve($expansion, $file, $selected, $offset, $inner, $site);
        }
        $builder->expansion = $expansion;
        $this->walk($expansion->children, $inner);
    }

    /**
     * C2-N-025 to C2-N-028: the blocks of the named section of the whole file, then every definition of the file
     * outside them. Shapes whose blocks would appear twice, or whose file reports findings, take the engine parse.
     *
     * @throws \MarkupCarve\Carve\Include\TypedIncludeFallback
     */
    private function section(
        TypedExpansion $expansion,
        string $section,
        TypedIncludedFile $file,
        TypedIncludeSite $inner,
        TypedIncludeSite $site,
    ): bool {
        $abbreviations = $this->abbreviations[$site->from ?? ''] ?? [];
        $linkKeys = $this->linkKeys[$site->from ?? ''] ?? [];
        $document = $this->wholeFile($file, $inner, $abbreviations, $linkKeys, false);
        $this->abbreviations[$file->id] = $document->ownAbbreviations + $abbreviations;
        $this->linkKeys[$file->id] = $document->ownLinkKeys + $linkKeys;
        if ($document->findings->holdsFindings()) {
            throw new TypedIncludeFallback('section of a file with findings');
        }
        $resolved = $this->wholeFile($file, $inner, $abbreviations, $linkKeys, true)->root;
        $lookup = new TypedSectionLookup();
        $path = $resolved === null ? null : $lookup->heading($resolved, $section);
        $heading = $path !== null;
        $path ??= $resolved === null ? null : $lookup->block($resolved, $section);
        if ($path === null) {
            return false;
        }
        $selected = $this->sectionBlocks($document->open->children ?? [], $path, $heading);
        $children = [...$selected, ...$this->sectionDefinitions($document->open->children ?? [], $selected)];
        foreach ($children as $child) {
            if ($child instanceof TypedFrameBuilder) {
                $child->leaves = $document->leaves();
            }
            $this->scopeDefinition($inner->scope, $child);
        }
        $expansion->children = $children;
        $this->findings->adoptIds(new TypedIdSpan($document->findings, PHP_INT_MIN, PHP_INT_MAX, true));
        $this->register($document);

        return true;
    }

    /**
     * The parse of a whole included file in its own definition scope; `$standalone` resolves and closes it.
     *
     * @param \MarkupCarve\Carve\Include\TypedIncludedFile $file
     * @param \MarkupCarve\Carve\Include\TypedIncludeSite $inner
     * @param array<string, string> $abbreviations
     * @param array<string, true> $linkKeys
     * @param bool $standalone
     */
    private function wholeFile(
        TypedIncludedFile $file,
        TypedIncludeSite $inner,
        array $abbreviations,
        array $linkKeys,
        bool $standalone,
    ): TypedTreeSink {
        $scope = $inner->scope->inner();

        return $this->parse($file->content, $file, $file->bom, $abbreviations, $linkKeys, true, $inner->origin, $scope, $standalone);
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $list
     * @param list<int> $path
     * @param bool $heading A heading selects itself and the blocks up to the next heading of its level or above.
     *
     * @throws \MarkupCarve\Carve\Include\TypedIncludeFallback
     *
     * @return list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node>
     */
    private function sectionBlocks(array $list, array $path, bool $heading): array
    {
        $index = (int)array_pop($path);
        foreach ($path as $step) {
            $item = $list[$step] ?? null;
            if (!$item instanceof TypedFrameBuilder) {
                throw new TypedIncludeFallback('section path');
            }
            $list = $item->children;
        }
        $target = $list[$index] ?? throw new TypedIncludeFallback('section path');
        if (!$heading) {
            return [$target];
        }
        if (!$target instanceof TypedFrameBuilder || $target->kind !== Frame::HEADING) {
            throw new TypedIncludeFallback('section path');
        }
        $out = [$target];
        for ($at = $index + 1; isset($list[$at]); $at++) {
            $item = $list[$at];
            if (
                $item instanceof TypedFrameBuilder && $item->kind === Frame::HEADING
                && $item->frame()->level <= $target->frame()->level
            ) {
                break;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Every definition of the file outside the selected blocks, in document order.
     *
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $items
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $selected
     *
     * @return list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node>
     */
    private function sectionDefinitions(array $items, array $selected): array
    {
        $taken = [];
        foreach ($selected as $item) {
            $taken[spl_object_id($item)] = true;
        }
        $out = [];
        $this->collectDefinitions($items, false, $taken, $out);

        return $out;
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $items
     * @param bool $inside Inside a selected block or a definition, where the engine took a definition twice.
     * @param array<int, true> $taken The selected blocks, by object id.
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $out
     *
     * @throws \MarkupCarve\Carve\Include\TypedIncludeFallback
     */
    private function collectDefinitions(array $items, bool $inside, array $taken, array &$out): void
    {
        foreach ($items as $item) {
            $definition = $this->isDefinition($item);
            $selected = isset($taken[spl_object_id($item)]);
            if ($definition && !$selected) {
                $inside ? throw new TypedIncludeFallback('definition inside the section') : $out[] = $item;
            }
            if ($item instanceof TypedFrameBuilder) {
                $this->collectDefinitions($item->children, $inside || $definition || $selected, $taken, $out);
            }
        }
    }

    private function isDefinition(TypedFrameBuilder|Node $item): bool
    {
        if ($item instanceof TypedFrameBuilder) {
            return $item->kind === Frame::FOOTNOTE || $item->kind === Frame::SNIPPET_DEF;
        }

        return $item instanceof LinkReferenceDefinition || $item instanceof AbbreviationDef;
    }

    /**
     * C2-N-053: the definitions among an include's children make its scope; a repeated key stays on the engine.
     *
     * @throws \MarkupCarve\Carve\Include\TypedIncludeFallback
     */
    private function scopeDefinition(TypedDefinitions $scope, TypedFrameBuilder|Node $child): void
    {
        if ($child instanceof LinkReferenceDefinition) {
            $scope->ownsLink($child->key) ? throw new TypedIncludeFallback('repeated key') : $scope->addLink($child);
        }
        if ($child instanceof AbbreviationDef) {
            $scope->ownsAbbreviation($child->key) ? throw new TypedIncludeFallback('repeated key') : $scope->addAbbreviation($child);
        }
        if ($child instanceof TypedFrameBuilder && $child->kind === Frame::FOOTNOTE) {
            $key = Utf8::repairIfNeeded($child->frame()->value);
            $scope->ownsFootnote($key) ? throw new TypedIncludeFallback('repeated key') : $scope->addFootnote($key, $child);
        }
    }

    private function carve(
        TypedExpansion $expansion,
        TypedIncludedFile $file,
        string $selected,
        int $offset,
        TypedIncludeSite $inner,
        TypedIncludeSite $site,
    ): void {
        $abbreviations = $this->abbreviations[$site->from ?? ''] ?? [];
        $linkKeys = $this->linkKeys[$site->from ?? ''] ?? [];
        $whole = null;
        if ($selected !== $file->content) {
            $origin = new TypedFindingOrigin($file->content, $file->bom, $file->id, $inner->origin->includedBy);
            $whole = $this->parse($file->content, $file, $file->bom, $abbreviations, $linkKeys, true, $origin, $inner->scope->inner());
            $abbreviations = $whole->ownAbbreviations + $abbreviations;
            $linkKeys = $whole->ownLinkKeys + $linkKeys;
        }
        $document = $this->parse(
            $selected,
            $file,
            $offset + $file->bom,
            $abbreviations,
            $linkKeys,
            $offset === 0,
            $inner->origin,
            $inner->scope,
        );
        $this->abbreviations[$file->id] = $document->ownAbbreviations + $abbreviations;
        $this->linkKeys[$file->id] = $document->ownLinkKeys + $linkKeys;
        $this->findings->adopt($document->findings);
        $this->register($document);
        foreach ($document->open->children ?? [] as $child) {
            if ($child instanceof TypedFrameBuilder) {
                $child->leaves = $document->leaves();
            }
            $expansion->children[] = $child;
        }
        if ($whole !== null) {
            $this->outsideDefinitions($expansion, $whole, $offset, strlen($selected));
        }
    }

    /**
     * C2-N-020: selected blocks inherit the top-level definitions from outside the selected lines.
     *
     * @throws \MarkupCarve\Carve\Include\TypedIncludeFallback
     */
    private function outsideDefinitions(TypedExpansion $expansion, TypedTreeSink $whole, int $offset, int $length): void
    {
        $scope = $expansion->scope;
        foreach ($whole->open->children ?? [] as $child) {
            if ($child instanceof TypedFrameBuilder && $child->kind === Frame::FOOTNOTE) {
                $start = $child->frame()->start;
                $key = Utf8::repairIfNeeded($child->frame()->value);
                if ($start >= $offset && $start < $offset + $length) {
                    continue;
                }
                if ($scope->ownsFootnote($key)) {
                    throw new TypedIncludeFallback('outside definition repeats a key');
                }
                $child->leaves = $whole->leaves();
                $scope->addFootnote($key, $child);
                $expansion->children[] = $child;
                $this->findings->adoptIds(new TypedIdSpan($whole->findings, $child->frame()->start, $child->frame()->end));
            } elseif ($child instanceof LinkReferenceDefinition || $child instanceof AbbreviationDef) {
                $this->outsideDefinition($expansion, $whole, $child, $offset, $length);
            } elseif ($child instanceof TypedFrameBuilder && $child->kind === Frame::SNIPPET_DEF) {
                $this->outsideSnippet($expansion, $whole, $child, $offset, $length);
            } elseif ($child instanceof TypedFrameBuilder && $this->holdsDefinition($child)) {
                throw new TypedIncludeFallback('nested definition outside the selection');
            }
        }
    }

    private function outsideDefinition(
        TypedExpansion $expansion,
        TypedTreeSink $whole,
        LinkReferenceDefinition|AbbreviationDef $definition,
        int $offset,
        int $length,
    ): void {
        $frame = $whole->frameOf($definition);
        $start = $frame->start ?? -1;
        if ($frame === null || ($start >= $offset && $start < $offset + $length)) {
            return;
        }
        $scope = $expansion->scope;
        if ($definition instanceof LinkReferenceDefinition) {
            if ($scope->ownsLink($definition->key)) {
                throw new TypedIncludeFallback('outside definition repeats a key');
            }
            $scope->addLink($definition);
        } else {
            if ($scope->ownsAbbreviation($definition->key)) {
                throw new TypedIncludeFallback('outside definition repeats a key');
            }
            $scope->addAbbreviation($definition);
        }
        $expansion->children[] = $definition;
        $this->findings->adoptIds(new TypedIdSpan($whole->findings, $frame->start, $frame->end));
    }

    private function outsideSnippet(
        TypedExpansion $expansion,
        TypedTreeSink $whole,
        TypedFrameBuilder $definition,
        int $offset,
        int $length,
    ): void {
        $start = $definition->frame()->start;
        if ($start >= $offset && $start < $offset + $length) {
            return;
        }
        $definition->leaves = $whole->leaves();
        $expansion->children[] = $definition;
        $this->findings->adoptIds(new TypedIdSpan($whole->findings, $start, $definition->frame()->end));
    }

    private function holdsDefinition(TypedFrameBuilder $builder): bool
    {
        $stack = $builder->children;
        while ($stack !== []) {
            $item = array_pop($stack);
            if ($item instanceof LinkReferenceDefinition || $item instanceof AbbreviationDef) {
                return true;
            }
            if ($item instanceof TypedFrameBuilder) {
                if ($item->kind === Frame::FOOTNOTE || $item->kind === Frame::SNIPPET_DEF) {
                    return true;
                }
                array_push($stack, ...$item->children);
            }
        }

        return false;
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Include\TypedIncludedFile $file
     * @param int $delta
     * @param array<string, string> $abbreviations
     * @param array<string, true> $linkKeys
     * @param bool $fileStart
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindingOrigin $origin
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $scope
     * @param bool $standalone
     */
    private function parse(
        string $source,
        TypedIncludedFile $file,
        int $delta,
        array $abbreviations,
        array $linkKeys,
        bool $fileStart,
        TypedFindingOrigin $origin,
        TypedDefinitions $scope,
        bool $standalone = false,
    ): TypedTreeSink {
        $positions = new TypedPositions($file->text, $delta, $file->id);
        $included = new TypedIncludedSource($abbreviations, $linkKeys, $origin, $positions, $scope, $standalone);
        $sink = new TypedTreeSink(
            $source,
            $this->positions,
            $this->headingIds,
            true,
            included: $included,
            symbols: $this->options->symbols,
        );
        (new BlockParser($sink))->parse($source, $fileStart);
        $this->sinks[] = $sink;

        return $sink;
    }

    private function code(IncludeNode $include, string $selected, int $start, TypedIncludedFile $file): CodeBlock
    {
        $end = $selected !== '' && str_ends_with($selected, "\n") ? strlen($selected) - 1 : strlen($selected);
        if ($end > 0 && $selected[$end - 1] === "\r" && str_ends_with($selected, "\r\n")) {
            $end--;
        }
        $syntax = $include->options?->code;

        return new CodeBlock(
            $selected === '' ? '' : str_replace("\r\n", "\n", $selected) . (str_ends_with($selected, "\n") ? '' : "\n"),
            syntax: is_string($syntax) ? $syntax : null,
            attrs: $include->attrs,
            pos: $this->positions ? (new TypedPositions($file->text, 0, $file->id))->typedPosition($start, $start + $end) : null,
            lang: $include->lang,
        );
    }

    /**
     * C2-N-031 to C2-N-034: a delimited include expands to the table of its file.
     *
     * @throws \LogicException
     */
    private function table(
        TypedFrameBuilder $builder,
        IncludeNode $node,
        TypedIncludedFile $file,
        int $first,
        int $last,
        TypedIncludeSite $site,
        TypedIncludeSite $inner,
        TypedExpansion $expansion,
    ): void {
        // Table mode reads `@code:csv` or `@code:tsv`, so the options are there.
        $options = $node->options ?? throw new LogicException('A delimited include has options');
        $include = new TypedTableInclude($file, $options, $builder->frame()->attrs, $this->positions);
        $table = $include->build($first, $last);
        if ($table instanceof DiagnosticCode) {
            $this->failure($table, $builder, $node, $site);

            return;
        }
        if ($include->malformed()) {
            $frame = new Frame(Frame::CODE, $file->bom);
            $frame->handle = $table;
            $code = DiagnosticCode::DelimitedTableMalformed;
            $this->findings->includeNote($frame, $code, Message::fill($code->value), $inner->origin);
        }
        $expansion->children = [$table];
        $expansion->copiesCaption = true;
        $builder->expansion = $expansion;
    }

    /**
     * The site of an include node for `includedBy` (C2-T-020): the file it is in and its range there.
     */
    private function siteOf(TypedFrameBuilder $builder, TypedIncludeSite $site): IncludeSite
    {
        return new IncludeSite($site->origin->file, $this->rangeOf($builder, $site));
    }

    /**
     * The range of a directive in its file, its caption included.
     */
    private function rangeOf(TypedFrameBuilder $builder, TypedIncludeSite $site): ByteRange
    {
        $frame = $builder->frame();
        $delta = $site->origin->delta;

        return new ByteRange($frame->start + $delta, ($builder->caption->end ?? $frame->end) + $delta);
    }

    private function before(Frame $frame, IncludeNode $node, int $depth): ?DiagnosticCode
    {
        if ($node->invalid !== null && $node->invalid !== []) {
            return DiagnosticCode::IncludeOptionInvalid;
        }
        $options = $node->options;
        $selections = (int)($node->section !== null) + (int)($options?->lines !== null)
            + (int)($options?->region !== null) + (int)($options?->rows !== null);
        if (
            $selections > 1 || ($node->section !== null && $options?->code !== null)
            || (($options?->rows !== null || $options?->cols !== null) && !$this->tableMode($frame, $node))
        ) {
            return DiagnosticCode::IncludeSelectionConflict;
        }
        if ($depth >= $this->options->includeDepth) {
            return DiagnosticCode::IncludeDepth;
        }

        return $this->bytes >= $this->options->includeBytes ? DiagnosticCode::IncludeBudget : null;
    }

    private function tableMode(Frame $frame, IncludeNode $node): bool
    {
        $code = $node->options?->code;

        return ($code === 'csv' || $code === 'tsv') && $frame->attrs?->exact('table') !== null;
    }

    /**
     * The request a host resolver receives (C2-N-008).
     *
     * @return array<string, string|int|array<string, string|int|bool|array<string>>>
     */
    private function request(IncludeNode $node, ?string $from): array
    {
        $request = ['path' => $node->path, 'options' => $this->requestOptions($node)];
        if ($node->section !== null) {
            $request['section'] = $node->section;
        }
        if ($from !== null) {
            $request['from'] = $from;
        }
        // The built-in file resolver refuses a larger file before it reads it whole; a host resolver may ignore this.
        $request['budget'] = $this->options->includeBytes - $this->bytes;

        return $request;
    }

    /**
     * @return array<string, string|int|bool|array<string>>
     */
    private function requestOptions(IncludeNode $node): array
    {
        $out = [];
        $options = $node->options;
        $fields = [
            'lines' => $options?->lines,
            'region' => $options?->region,
            'rows' => $options?->rows,
            'cols' => $options?->cols,
            'shift' => $options?->shift,
            'code' => $options?->code,
        ];
        foreach ($fields as $key => $value) {
            if ($value !== null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, string|int|array<string, string|int|bool|array<string>>> $request
     */
    private function resolve(array $request): TypedIncludeAnswer
    {
        $resolver = $this->options->includeResolver;
        try {
            $answer = $resolver === null ? ['error' => 'unreadable'] : $resolver($request);
        } catch (Throwable) {
            return new TypedIncludeAnswer('', null, DiagnosticCode::IncludeUnreadable);
        }
        if (!is_array($answer)) {
            return new TypedIncludeAnswer('', null, DiagnosticCode::IncludeUnreadable);
        }
        $error = $answer['error'] ?? null;
        $id = $answer['id'] ?? null;
        if ($error === 'size_exceeded' && is_string($id)) {
            return new TypedIncludeAnswer('', $id, DiagnosticCode::IncludeBudget);
        }
        if ($error !== null) {
            $code = is_string($error) ? self::RESOLVER_ERRORS[$error] ?? null : null;

            return new TypedIncludeAnswer('', null, $code ?? DiagnosticCode::IncludeUnreadable);
        }
        $text = $answer['text'] ?? null;

        return is_string($text) && is_string($id)
            ? new TypedIncludeAnswer($text, $id) : new TypedIncludeAnswer('', null, DiagnosticCode::IncludeUnreadable);
    }

    private function failure(DiagnosticCode $code, TypedFrameBuilder $builder, IncludeNode $node, TypedIncludeSite $site): void
    {
        $range = $this->rangeOf($builder, $site);
        $this->findings->includeNote($builder->frame(), $code, $this->messages->failure($code, $node), $site->origin, $range);
    }
}
