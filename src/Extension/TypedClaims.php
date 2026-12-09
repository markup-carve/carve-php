<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Citation;
use MarkupCarve\Carve\Ast\Generated\CitationDefinition;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\Diagnostics\TypedNodePaths;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Resolve\TypedPlainText;
use MarkupCarve\Carve\Writer\ExtensionSource;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use WeakMap;

/**
 * C2-X-005: the claim pass of the typed parse, as `Extensions` runs it on engine nodes. Each claimed core node is
 * replaced with the node its transform gives, outside in; a fallback is not claimed again (C2-X-016). A claim this
 * pass cannot match byte for byte throws `TypedClaimFallback` and the caller parses with the engine.
 *
 * @internal
 */
final class TypedClaims
{
    /**
     * The definitions with a transform, by the readonly class of the core node they claim, in declaration order.
     *
     * @var array<class-string, array<\MarkupCarve\Carve\Extension\ExtensionDefinition>>
     */
    private array $claimants = [];

    /**
     * @var array<string, string>
     */
    private array $used = [];

    private bool $claimed = false;

    /**
     * @var array<int, \MarkupCarve\Carve\Extension\ClaimRecord>
     */
    private array $calls = [];

    /**
     * The inline extensions inside a heading.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\InlineExtension, true>
     */
    private WeakMap $headed;

    private bool $claimedInHeading = false;

    public readonly ClaimMoves $moves;

    /**
     * The claims whose transform gave no valid extension node, each keeping its core node.
     *
     * @var list<\MarkupCarve\Carve\Extension\RefusedClaim>
     */
    private array $refused = [];

    private ?FallbackLowering $lowering = null;

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Generated\Div, string> $sourceNames
     * @param array<string, true> $linkKeys The link keys of the source, for the spelling of a claimed body.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     * @param \MarkupCarve\Carve\Extension\SlotCopies $slotCopies
     * @param bool $includes Whether the tree holds expanded includes.
     *
     * @throws \MarkupCarve\Carve\Extension\TypedClaimFallback
     */
    public function __construct(
        private readonly array $definitions,
        private readonly WeakMap $sourceNames,
        private readonly array $linkKeys,
        private readonly ?array $quotes = null,
        private readonly SlotCopies $slotCopies = SlotCopies::Refused,
        private readonly bool $includes = false,
    ) {
        $this->headed = new WeakMap();
        $this->moves = new ClaimMoves();
        $types = ['div' => Div::class, 'fence' => CodeBlock::class, 'inline' => InlineExtension::class, 'leaf' => LeafExtension::class];
        foreach ($definitions as $definition) {
            $type = $types[$definition->matcher?->form->value ?? ''] ?? null;
            if ($type === null || $definition->transform === null) {
                continue;
            }
            if ($definition->parent !== null) {
                throw new TypedClaimFallback();
            }
            $this->claimants[$type][] = $definition;
        }
    }

    /**
     * C2-X-005, C2-H-143: a heading holds a claimed node, so its id and key read the claimed node, while the sink
     * resolved them before the claim.
     */
    public function claimedInHeading(): bool
    {
        return $this->claimedInHeading;
    }

    /**
     * @return list<\MarkupCarve\Carve\Extension\RefusedClaim>
     */
    public function refused(): array
    {
        return $this->refused;
    }

    /**
     * `extension-fallback-rendered` for each refused claim, at its core node in `$before`, the tree before the claims,
     * where a claim keeps every path it does not replace.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function refusedEntries(Document $before): array
    {
        if ($this->refused === []) {
            return [];
        }
        $nodes = array_map(static fn (RefusedClaim $refused): Node => $refused->node, $this->refused);
        $paths = (new TypedNodePaths())->collect($before, $nodes);
        $code = DiagnosticCode::ExtensionFallbackRendered;
        [$severity, $channel] = Tables::DIAGNOSTICS[$code->value];
        $out = [];
        foreach ($this->refused as $refused) {
            $pos = property_exists($refused->node, 'pos') ? $refused->node->pos : null;
            $out[] = (new TypedDiagnostic(
                $code,
                Severity::from($severity),
                Channel::from($channel),
                'Invalid transform of ' . $refused->name . '; the core source node was retained',
                $paths[$refused->node] ?? null,
                $pos instanceof Position ? new ByteRange($pos->startOffset, $pos->endOffset) : null,
                $pos instanceof Position ? $pos->file : null,
            ))->toPublic();
        }

        return $out;
    }

    /**
     * The transform calls made so far, for an engine claim pass that replays them.
     */
    public function replay(): ClaimReplay
    {
        return new ClaimReplay($this->calls);
    }

    /**
     * @throws \MarkupCarve\Carve\Extension\TypedClaimFallback With the transform calls made so far.
     */
    public function apply(Document $doc): Document
    {
        if ($this->claimants === []) {
            return $doc;
        }
        $copied = $this->includes ? $this->copiedCaptions($doc) : null;
        $rewriter = new ChildListRewriter(
            $this->editList(...),
            [ChildSlot::Fallback, ChildSlot::Columns],
            enter: $copied === null ? null : static fn (Node $node): bool => !isset($copied[$node]),
        );
        try {
            $out = $rewriter->document($doc);
        } catch (TypedClaimFallback) {
            throw new TypedClaimFallback(new ClaimReplay($this->calls));
        }
        if (!$this->claimed) {
            return $doc;
        }
        $this->moves->tree = $out;
        $used = $this->used($out);
        if ($used === []) {
            return $out;
        }
        ksort($used, SORT_STRING);
        $declarations = [];
        foreach ($used as $name => $version) {
            $declarations[] = new DocumentExtensionsItem($name, false, $version, $this->slotsOf($name));
        }

        return $out->withExtensions($declarations);
    }

    /**
     * The caption of an expanded include, which its expansion holds a copy of: the engine claims only the copy.
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, true>|null
     */
    private function copiedCaptions(Document $doc): ?WeakMap
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true> $copied */
        $copied = new WeakMap();
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof IncludeNode && $node->children !== null && $node->caption !== null) {
                $copied[$node->caption] = true;
            }
        }

        return count($copied) === 0 ? null : $copied;
    }

    /**
     * The qualified extensions the tree holds outside fallbacks, with their versions.
     *
     * @return array<string, string>
     */
    private function used(Document $doc): array
    {
        $this->used = [];
        (new ChildListRewriter($this->collectUsed(...), [ChildSlot::Fallback, ChildSlot::Columns]))->document($doc);

        return $this->used;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function editList(array $items, ChildSlot $slot): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item instanceof Heading && isset($this->claimants[InlineExtension::class])) {
                $this->markHeaded($item);
            }
            $out[] = $this->replace($item);
        }

        return $out;
    }

    private function replace(Node $node): Node
    {
        foreach ($this->claimants[$node::class] ?? [] as $definition) {
            $matcher = $definition->matcher;
            $transform = $definition->transform;
            if ($matcher === null || $transform === null || !$this->matches($node, $matcher->form->value, $matcher->name)) {
                continue;
            }
            $source = $this->source($node, $matcher->form->value, $matcher->name);
            $unresolved = new UnresolvedClaim($node);
            $unresolved->nameCopies($this->sourceNames);
            $site = new TypedClaimSite($unresolved, $this);
            $claim = new Claim($matcher->form, $matcher->name, ClaimSource::fromRecord($source), $site, $this->quotes);
            $transformed = $transform->transform($claim);
            $this->calls[] = new ClaimRecord($transform, $claim, $transformed);
            if ($transformed === null) {
                continue;
            }
            $this->claimed = true;
            if ($node instanceof InlineExtension && isset($this->headed[$node])) {
                $this->claimedInHeading = true;
            }
            if (!$this->conforms($transformed, $claim, $definition)) {
                // C2-X-050: the engine keeps the claimed core node of a transform it refuses, and reports it.
                $this->refused[] = new RefusedClaim($node, $definition->name);

                break;
            }
            $extension = $this->attach($this->valid($transformed, $claim, $definition, $unresolved), $source, $node, $claim);
            $unresolved->moveCopies($this->moves);
            $this->moves->claimed($node, $extension);

            return $extension;
        }

        return $node;
    }

    /**
     * The rewriter edits a list before the lists below it, so a heading's inline extensions are known before a claim
     * reaches them.
     */
    private function markHeaded(Heading $heading): void
    {
        foreach ((new NodeWalker($heading))->walk() as $inside) {
            if ($inside instanceof InlineExtension) {
                $this->headed[$inside] = true;
            }
        }
    }

    private function matches(Node $node, string $form, string $name): bool
    {
        return match (true) {
            $form === 'div' && $node instanceof Div => ($this->sourceNames[$node] ?? null) === $name,
            $form === 'fence' && $node instanceof CodeBlock => $node->syntax === $name,
            $form === 'inline' && $node instanceof InlineExtension => $node->name === $name,
            $form === 'leaf' && $node instanceof LeafExtension => $node->name === $name,
            default => false,
        };
    }

    /**
     * C2-X-015, C2-X-018: the transform gives one extension node of the claimed role with the declared name and version.
     *
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Generated\BlockExtension|\MarkupCarve\Carve\Ast\Generated\InlineExtension $node
     */
    private function conforms(Node $node, Claim $claim, ExtensionDefinition $definition): bool
    {
        $extension = match (true) {
            $claim->form === ClaimForm::Inline && $node instanceof InlineExtension => $node,
            $claim->form !== ClaimForm::Inline && $node instanceof BlockExtension => $node,
            default => null,
        };

        return $extension !== null && $extension->name === $definition->name && $extension->version === $definition->version;
    }

    /**
     * C2-X-022: one extension node of the claimed role with the declared name and version, which
     * holds no core inline extension. The engine resolves the fallback after the claims (C2-X-032) but leaves the
     * copies in the slots unresolved: a slot copy a resolve numbers or keys follows `$slotCopies`.
     *
     * @throws \MarkupCarve\Carve\Extension\TypedClaimFallback
     */
    private function valid(
        BlockExtension|InlineExtension $extension,
        Claim $claim,
        ExtensionDefinition $definition,
        UnresolvedClaim $claimed,
    ): BlockExtension|InlineExtension {
        $refused = $this->slotCopies === SlotCopies::Refused;
        if ($this->engineShaped($extension, $refused)) {
            throw new TypedClaimFallback();
        }
        $extension = ($this->lowering ??= new FallbackLowering($this->moves))->of($claimed->resolved($extension, $this->slotCopies));
        if (!$refused) {
            return $extension;
        }
        foreach ($extension->slots->items ?? [] as $slot) {
            foreach ($slot as $item) {
                foreach ((new NodeWalker($item))->walk() as $inside) {
                    if ($this->resolvedAfter($inside)) {
                        throw new TypedClaimFallback();
                    }
                }
            }
        }

        return $extension;
    }

    /**
     * A caption is read only where slot copies are not refused.
     */
    private function engineShaped(BlockExtension|InlineExtension $extension, bool $refused): bool
    {
        if (!$refused) {
            return false;
        }
        foreach ((new NodeWalker($extension))->walk() as $inside) {
            if ($inside instanceof Caption) {
                return true;
            }
        }

        return false;
    }

    /**
     * The kinds `Resolver::listNode()` numbers, keys or records (a reference link takes its href there).
     */
    private function resolvedAfter(Node $node): bool
    {
        return $node instanceof Heading || $node instanceof Caption || $node instanceof CaptionNumber
            || $node instanceof FootnoteRef || $node instanceof InlineFootnote || $node instanceof CitationGroup
            || $node instanceof Xref || $node instanceof FigureGroup || $node instanceof Table || $node instanceof Comment
            || $node instanceof Math && $node->numberPrefix !== null || $node instanceof Image && $node->longDescription !== null
            || ($node instanceof Link || $node instanceof Image) && $node->key !== null
            || $node instanceof Abbreviation || $node instanceof AbbreviationDef || $node instanceof Citation
            || $node instanceof CitationDefinition || $node instanceof Footnote || $node instanceof LinkReferenceDefinition;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\BlockExtension|\MarkupCarve\Carve\Ast\Generated\InlineExtension $node
     * @param array<string, string> $source
     * @param \MarkupCarve\Carve\Ast\Node $claimed
     * @param \MarkupCarve\Carve\Extension\Claim $claim
     */
    private function attach(BlockExtension|InlineExtension $node, array $source, Node $claimed, Claim $claim): Node
    {
        $attrs = $claim->form === ClaimForm::Div && $claimed instanceof Div ? $claim->divAttrs($claimed->attrs) : $this->attrsOf($claimed);
        $node = $attrs === null ? $node : $node->withAttrs($attrs);

        return $node instanceof InlineExtension
            ? $node->withSource(new InlineExtensionSource(
                InlineExtensionForm::Inline,
                $source['name'],
                $source['body'],
                $source['title'] ?? null,
                $source['groupLabel'] ?? null,
            ))->withPos($this->positionOf($claimed))
            : $node->withSource(new BlockExtensionSource(
                BlockExtensionForm::from($source['form']),
                $source['name'],
                $source['body'],
                $source['title'] ?? null,
                $source['groupLabel'] ?? null,
            ))->withPos($this->positionOf($claimed));
    }

    private function positionOf(Node $node): ?Position
    {
        return match (true) {
            $node instanceof Div, $node instanceof CodeBlock => $node->pos,
            $node instanceof InlineExtension, $node instanceof LeafExtension => $node->pos,
            default => null,
        };
    }

    private function attrsOf(Node $node): ?Attributes
    {
        return match (true) {
            $node instanceof CodeBlock, $node instanceof InlineExtension, $node instanceof LeafExtension => $node->attrs,
            default => null,
        };
    }

    /**
     * C2-X-024, C2-X-026: the source record of a claimed node.
     *
     * @throws \MarkupCarve\Carve\Extension\TypedClaimFallback
     *
     * @return array<string, string>
     */
    private function source(Node $node, string $form, string $name): array
    {
        return match (true) {
            $node instanceof Div => $this->divSource($node, $name),
            $node instanceof CodeBlock => $this->described(
                ['form' => 'fence', 'name' => $name, 'body' => $node->value],
                $node->title === null ? null : (new TypedPlainText())->of($this->nodes($node->title)),
                $node->groupLabel,
            ),
            $node instanceof LeafExtension => [

                'form' => 'leaf',
                'name' => $name,
                'body' => substr(
                    rtrim($this->written([new LeafExtension($name, $node->children)]), "\n"),
                    strlen($name) + 3,
                    -1,
                ),
            ],
            $node instanceof InlineExtension => [

                'form' => 'inline',
                'name' => $name,
                'body' => substr(
                    rtrim($this->written([new Paragraph([new InlineExtension($node->children, $name)])]), "\n"),
                    strlen($name) + 2,
                    -1,
                ),
            ],
            default => throw new TypedClaimFallback(),
        };
    }

    /**
     * C2-X-024, C2-X-026: the source record of a div; a title other than plain text is recorded as the writer spells it.
     *
     * @return array<string, string>
     */
    public function divSource(Div $div, string $name): array
    {
        $title = $div->title;
        $text = null;
        if ($title === []) {
            $text = '';
        } elseif ($title !== null) {
            $first = $title[0];
            $text = count($title) === 1 && $first instanceof Text ? $first->value : '';
            if (!ExtensionSource::isPlainTitle($text)) {
                [$spelled, $body] = ExtensionSource::divParts($this->written([new Div($div->children, title: $title)]));

                return $this->described(['form' => 'div', 'name' => $name, 'body' => $body], $spelled, $div->groupLabel);
            }
        }

        return $this->described(['form' => 'div', 'name' => $name, 'body' => $this->written($div->children)], $text, $div->groupLabel);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $inlines
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $inlines): array
    {
        $out = [];
        foreach ($inlines as $inline) {
            if ($inline instanceof Node) {
                $out[] = $inline;
            }
        }

        return $out;
    }

    public function divName(Div $div): ?string
    {
        return $this->sourceNames[$div] ?? null;
    }

    /**
     * @param array<string, string> $source
     * @param string|null $groupLabel
     * @param string|null $title
     *
     * @return array<string, string>
     */
    private function described(array $source, ?string $title, ?string $groupLabel): array
    {
        if ($title !== null) {
            $source['title'] = $title;
        }
        if ($groupLabel !== null) {
            $source['groupLabel'] = $groupLabel;
        }

        return $source;
    }

    /**
     * C2-X-026: the canonical spelling of blocks.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     */
    private function written(array $blocks): string
    {
        // The writer reads no positions, which a render parse gives the nodes a claim is handed (`ClaimScope`).
        $tree = (new ReadonlyInput(positions: false))->tree(new Document(array_values($blocks), AstVersion::CURRENT));
        $children = $tree['children'] ?? [];

        return Writer::writeBlocks(is_array($children) ? $children : [], ['linkKeys' => $this->linkKeys]);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function collectUsed(array $items, ChildSlot $slot): array
    {
        foreach ($items as $item) {
            $extension = $item instanceof BlockExtension || $item instanceof InlineExtension ? $item : null;
            if ($extension !== null && str_contains($extension->name, '.') && $extension->version !== null) {
                $this->used[$extension->name] = $extension->version;
            }
        }

        return $items;
    }

    /**
     * @return array<int, string>
     */
    private function slotsOf(string $name): array
    {
        foreach ($this->definitions as $definition) {
            if ($definition->name === $name) {
                return array_values($definition->slots);
            }
        }

        return [];
    }
}
