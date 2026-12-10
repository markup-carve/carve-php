<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\DistinctNodes;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Citation;
use MarkupCarve\Carve\Ast\Generated\CitationDefinition;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Directive;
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
use MarkupCarve\Carve\Resolve\TypedPlainText;
use MarkupCarve\Carve\Writer\ExtensionSource;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use WeakMap;
use function count;
use function is_array;
use function strlen;

/**
 * C2-X-005: the claim pass of the typed parse, as `Extensions` runs it on engine nodes. Each claimed core node is
 * replaced with the node its transform gives, outside in; a fallback is not claimed again (C2-X-016).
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

    private bool $resolveAgain = false;

    public readonly ClaimMoves $moves;

    /**
     * The claims whose transform gave no valid extension node, each keeping its core node.
     *
     * @var list<\MarkupCarve\Carve\Extension\RefusedClaim>
     */
    private array $refused = [];

    private ?FallbackLowering $lowering = null;

    /**
     * The core nodes of refused claims, as found and as kept, which the rewriter does not enter again.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $kept;

    /**
     * @var (\Closure(\MarkupCarve\Carve\Ast\Node): bool)|null
     */
    private ?Closure $enter = null;

    /**
     * A definition names the extension slot that alone may hold its node (C2-X-002).
     */
    private bool $parented = false;

    /**
     * The extension slots each node is an item of, in the order the rewriter edits them.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, list<\MarkupCarve\Carve\Extension\ParentSlot>>
     */
    private WeakMap $slotItems;

    /**
     * The declared slot names of each extension, in the order the rewriter visits them.
     *
     * @var array<string, list<string>>
     */
    private array $slotOrder = [];

    /**
     * The extension nodes the transforms gave, which alone can hold one node object twice.
     *
     * @var list<\MarkupCarve\Carve\Ast\Generated\BlockExtension|\MarkupCarve\Carve\Ast\Generated\InlineExtension>
     */
    private array $given = [];

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Generated\Div, string> $sourceNames
     * @param array<string, true> $linkKeys The link keys of the source, for the spelling of a claimed body.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     * @param \MarkupCarve\Carve\Extension\SlotCopies $slotCopies
     * @param bool $includes Whether the tree holds expanded includes.
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered The registered renderers by name and version:
     *   resolution visits the slots of their extension nodes instead of the fallback (C2-X-032).
     */
    public function __construct(
        private readonly array $definitions,
        private readonly WeakMap $sourceNames,
        private readonly array $linkKeys,
        private readonly ?array $quotes = null,
        private readonly SlotCopies $slotCopies = SlotCopies::Refused,
        private readonly bool $includes = false,
        private readonly array $rendered = [],
    ) {
        $this->headed = new WeakMap();
        $this->moves = new ClaimMoves();
        $this->kept = new WeakMap();
        $this->slotItems = new WeakMap();
        $types = ['div' => Div::class, 'fence' => CodeBlock::class, 'inline' => InlineExtension::class, 'leaf' => LeafExtension::class];
        foreach ($definitions as $definition) {
            $type = $types[$definition->matcher?->form->value ?? ''] ?? null;
            if ($type === null || $definition->transform === null) {
                continue;
            }
            $this->claimants[$type][] = $definition;
            $this->parented = $this->parented || $definition->parent !== null;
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
     * Whether a transform's result holds one node object in two places, which the engine copies.
     */
    public function sharesNodes(): bool
    {
        return (new DistinctNodes())->shared($this->given);
    }

    /**
     * C2-X-032: the engine resolves after the claims, so the claimed tree resolves again where resolving before them
     * gives other results: a claim in a heading, a node a transform built that the resolve fills, or (refused slot
     * copies) a caption or resolved node in a claimed node a host renderer reads.
     */
    public function resolvesAgain(): bool
    {
        return $this->claimedInHeading || $this->resolveAgain;
    }

    /**
     * @return list<\MarkupCarve\Carve\Extension\RefusedClaim>
     */
    public function refused(): array
    {
        return $this->refused;
    }

    /**
     * The transform calls made so far, for an engine claim pass that replays them.
     */
    public function replay(): ClaimReplay
    {
        return new ClaimReplay($this->calls);
    }

    public function apply(Document $doc): Document
    {
        if ($this->claimants === []) {
            return $doc;
        }
        $copied = $this->includes ? $this->copiedCaptions($doc) : null;
        $this->enter = function (Node $node) use ($copied): bool {
            if ($this->parented && ($node instanceof BlockExtension || $node instanceof InlineExtension)) {
                $this->noteSlotItems($node);
            }

            return !isset($this->kept[$node]) && ($copied === null || !isset($copied[$node]));
        };
        foreach ($doc->extensions ?? [] as $declared) {
            $this->slotOrder[$declared->name] = $declared->slots;
        }
        $out = $this->rewriter()->document($doc);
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
            $out[] = $this->replace($item, $slot === ChildSlot::Slots ? $this->slotOf($item) : null);
        }

        return $out;
    }

    private function rewriter(): ChildListRewriter
    {
        return new ChildListRewriter($this->editList(...), [ChildSlot::Fallback, ChildSlot::Columns], $this->slotOrder, $this->enter);
    }

    /**
     * C2-X-002: the slot each item of an extension node's slots sits in, for a definition with a parent.
     */
    private function noteSlotItems(BlockExtension|InlineExtension $node): void
    {
        $items = $node->slots->items ?? [];
        // The rewriter visits the declared slots first, then the others in stored order.
        foreach (array_unique([...$this->slotOrder[$node->name] ?? [], ...array_keys($items)]) as $slot) {
            $parent = new ParentSlot($node->name, (string)$slot);
            foreach ($items[$slot] ?? [] as $item) {
                $places = $this->slotItems[$item] ?? [];
                $places[] = $parent;
                $this->slotItems[$item] = $places;
            }
        }
    }

    private function slotOf(Node $item): ?ParentSlot
    {
        $places = $this->slotItems[$item] ?? null;
        if ($places === null) {
            return null;
        }
        $parent = array_shift($places);
        $this->slotItems[$item] = $places;

        return $parent;
    }

    private function replace(Node $node, ?ParentSlot $parent = null): Node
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
            if (!$this->conforms($transformed, $claim, $definition) || !$this->placed($definition, $parent)) {
                return $this->refuse($node, $definition->name);
            }
            $extension = $this->attach($this->valid($transformed, $claim, $definition, $unresolved), $source, $node, $claim);
            $this->given[] = $extension;
            $unresolved->moveCopies($this->moves);
            $this->moves->claimed($node, $extension);

            return $extension;
        }

        return $node;
    }

    /**
     * C2-X-050: the engine keeps the claimed core node of a transform it refuses, claims below it, and reports it. The
     * claims below run here, so the node the report names is the one the tree keeps.
     */
    private function refuse(Node $node, string $name): Node
    {
        $this->kept[$node] = true;
        $kept = $this->rewriter()->rewrite($node);
        $this->kept[$kept] = true;
        $this->refused[] = new RefusedClaim($kept, $name);

        return $kept;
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
     * C2-X-015: a definition with a parent claims only an item of that extension slot.
     */
    private function placed(ExtensionDefinition $definition, ?ParentSlot $parent): bool
    {
        $own = $definition->parent;

        return $own === null || $parent !== null && $own->name === $parent->name && $own->slot === $parent->slot;
    }

    /**
     * C2-X-022: one extension node of the claimed role with the declared name and version, which holds no core inline
     * extension. The engine resolves the view of the extension node after the claims (C2-X-032): a slot copy a resolve
     * numbers or keys follows `$slotCopies`, and where the results of the parse's resolve would differ, the tree
     * resolves again.
     */
    private function valid(
        BlockExtension|InlineExtension $extension,
        Claim $claim,
        ExtensionDefinition $definition,
        UnresolvedClaim $claimed,
    ): BlockExtension|InlineExtension {
        $refused = $this->slotCopies === SlotCopies::Refused;
        if ($this->engineShaped($extension, $refused)) {
            $this->resolveAgain = true;
        }
        $extension = ($this->lowering ??= new FallbackLowering($this->moves))->of($claimed->resolved($extension, $this->slotCopies));
        $this->resolveAgain = $this->resolveAgain || $claimed->built;
        if ($this->resolveAgain) {
            return $extension;
        }
        if ($this->slotCopies === SlotCopies::Unresolved && isset($this->rendered[$extension->name . "\0" . $extension->version])) {
            // The parse resolved the fallback; resolution visits the rendered view instead.
            $this->resolveAgain = $this->holdsResolved([$extension]);
        } elseif ($refused) {
            foreach ($extension->slots->items ?? [] as $slot) {
                $this->resolveAgain = $this->resolveAgain || $this->holdsResolved($slot);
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
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function holdsResolved(array $nodes): bool
    {
        foreach ($nodes as $node) {
            foreach ((new NodeWalker($node))->walk() as $inside) {
                if ($this->resolvedAfter($inside)) {
                    return true;
                }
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
    private function attach(
        BlockExtension|InlineExtension $node,
        array $source,
        Node $claimed,
        Claim $claim,
    ): BlockExtension|InlineExtension {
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
     * @throws \LogicException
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
            default => throw new LogicException('A ' . $form . ' claim of a ' . $node::class),
        };
    }

    /**
     * C2-X-024, C2-X-026: the source record of a div; a title other than plain text is recorded as the writer spells it.
     * A transform may hand another node (`Claim::divSourceOf()`): its title and child blocks are read the same way.
     *
     * @return array<string, string>
     */
    public function divSource(Node $div, string $name): array
    {
        $title = $this->titleOf($div);
        $text = null;
        if ($title === []) {
            $text = '';
        } elseif ($title !== null) {
            $first = $title[0];
            $text = count($title) === 1 && $first instanceof Text ? $first->value : '';
            if (!ExtensionSource::isPlainTitle($text)) {
                $core = new Div($this->blocksOf($div), title: $title);
                [$spelled, $body] = ExtensionSource::divParts($this->written([$core]));

                return $this->described(['form' => 'div', 'name' => $name, 'body' => $body], $spelled, $this->groupLabelOf($div));
            }
        }
        $body = $div instanceof Div ? $this->written($div->children) : $this->writtenChildren($div);

        return $this->described(['form' => 'div', 'name' => $name, 'body' => $body], $text, $this->groupLabelOf($div));
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function titleOf(Node $node): ?array
    {
        return match (true) {
            $node instanceof Div, $node instanceof Admonition, $node instanceof Directive, $node instanceof CodeBlock => $node->title,
            default => null,
        };
    }

    private function groupLabelOf(Node $node): ?string
    {
        return $node instanceof Div || $node instanceof CodeBlock ? $node->groupLabel : null;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function blocksOf(Node $node): array
    {
        return $node instanceof Div || $node instanceof Admonition || $node instanceof Directive ? $node->children : [];
    }

    /**
     * The writer's spelling of the `children` of any node, as the engine writes them: inline children are refused.
     */
    private function writtenChildren(Node $node): string
    {
        $children = (new ReadonlyInput(positions: false))->subtree($node)['children'] ?? [];

        return Writer::writeBlocks(is_array($children) ? $children : [], ['linkKeys' => $this->linkKeys]);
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
