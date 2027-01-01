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
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Resolve\TypedPlainText;
use MarkupCarve\Carve\Writer\ClaimedDivSpelling;
use MarkupCarve\Carve\Writer\ExtensionSource;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadbackScope;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use WeakMap;
use function count;
use function strlen;

/**
 * C2-X-005: the claim pass of the typed parse, as `Extensions` runs it on engine nodes. Each claimed core node is
 * replaced with the node its transform gives, outside in; a fallback is not claimed again (C2-X-016).
 *
 * @phpstan-type ClaimedNode \MarkupCarve\Carve\Ast\Node\Div|\MarkupCarve\Carve\Ast\Node\CodeBlock
 *   |\MarkupCarve\Carve\Ast\Node\InlineExtension|\MarkupCarve\Carve\Ast\Node\LeafExtension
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
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\InlineExtension, true>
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

    private ?ChildListRewriter $rewriter = null;

    private readonly ClaimLines $claimLines;

    private readonly UnclaimedOpeners $openers;

    private ClaimedSource $claimedSource;

    /**
     * The core nodes refused in the innermost result, as found and as kept, which the rewriter does not enter again.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $kept;

    /**
     * @var (\Closure(\MarkupCarve\Carve\Ast\Node): (bool|\MarkupCarve\Carve\Ast\Node))|null
     */
    private ?Closure $enter = null;

    private readonly ClaimChain $chain;

    /**
     * The claim of each extension node a transform gave.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Extension\TypedClaimResult>
     */
    private WeakMap $results;

    /**
     * A definition names the extension slot that alone may hold its node (C2-X-002).
     */
    private bool $parented = false;

    /**
     * The slots of the items in the innermost result, or outside of results.
     */
    private SlotPlaces $places;

    /**
     * The declared slot names of each extension, in the order the rewriter visits them.
     *
     * @var array<string, list<string>>
     */
    private array $slotOrder = [];

    /**
     * The extension nodes the transforms gave, which alone can hold one node object twice.
     *
     * @var list<\MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension>
     */
    private array $given = [];

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node\Div, string> $sourceNames
     * @param array<string, true> $linkKeys The link keys of the source, for the spelling of a claimed body.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     * @param \MarkupCarve\Carve\Extension\SlotCopies $slotCopies
     * @param bool $includes Whether the tree holds expanded includes.
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered The registered renderers by name and version:
     *   resolution visits the slots of their extension nodes instead of the fallback (C2-X-032).
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    public function __construct(
        private readonly array $definitions,
        private readonly WeakMap $sourceNames,
        private readonly array $linkKeys,
        private readonly ?array $quotes = null,
        private readonly SlotCopies $slotCopies = SlotCopies::Refused,
        private readonly bool $includes = false,
        private readonly array $rendered = [],
        private readonly ?ReadbackScope $scope = null,
    ) {
        $this->headed = new WeakMap();
        $this->moves = new ClaimMoves();
        $this->kept = new WeakMap();
        $this->results = new WeakMap();
        $this->claimLines = new ClaimLines();
        $this->chain = new ClaimChain();
        $this->places = new SlotPlaces();
        $this->openers = new UnclaimedOpeners($definitions, $sourceNames);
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
        $this->claimedSource = new ClaimedSource($doc, $this->scope);
        $copied = $this->includes ? (new CopiedCaptions())->of($doc) : null;
        $this->enter = function (Node $node) use ($copied): bool|Node {
            if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
                $result = $this->results[$node] ?? null;
                if ($result !== null) {
                    return $this->rewriteResult($node, $result);
                }
                if ($this->parented) {
                    $this->places->note($node, $this->slotOrder[$node->name] ?? []);
                }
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
            $out[] = $this->replace($item, $slot === ChildSlot::Slots ? $this->places->of($item) : null);
        }

        return $out;
    }

    private function rewriter(): ChildListRewriter
    {
        return $this->rewriter ??= new ChildListRewriter(
            $this->editList(...),
            [ChildSlot::Fallback, ChildSlot::Columns],
            $this->slotOrder,
            $this->enter,
        );
    }

    private function replace(Node $node, ?ParentSlot $parent = null): Node
    {
        foreach ($this->claimants[$node::class] ?? [] as $definition) {
            $matcher = $definition->matcher;
            $transform = $definition->transform;
            if ($matcher === null || $transform === null || !$this->matches($node, $matcher->form->value, $matcher->name)) {
                continue;
            }
            try {
                $source = $this->source($node, $matcher->form, $matcher->name);
            } catch (UnwritableClaim $thrown) {
                return $this->refuse($node, $definition->name, $thrown->getMessage());
            }
            $unresolved = new UnresolvedClaim($node);
            $unresolved->nameCopies($this->sourceNames);
            $site = new TypedClaimSite($unresolved, $this);
            $claim = new Claim($matcher->form, $matcher->name, $source, $site, $this->quotes);
            if ($this->chain->inside()) {
                if ($this->chain->repeats($claim)) {
                    return $node;
                }
                if ($this->placed($definition, $parent) && $this->chain->failed($definition->name, $claim)) {
                    return $this->refuse($node, $definition->name, EndlessClaim::FAILURE);
                }
            }
            $call = (new ClaimRecord($transform, $claim))->called();
            $this->calls[] = $call;
            if ($call->failure !== null) {
                return $this->refuse($node, $definition->name, $call->failure);
            }
            $transformed = $call->result;
            if ($transformed === null) {
                continue;
            }
            $this->claimed = true;
            if ($node instanceof InlineExtension && isset($this->headed[$node])) {
                $this->claimedInHeading = true;
            }
            $nesting = $this->chain->nesting($transformed, $site);
            if ($nesting === null || !$this->conforms($transformed, $claim, $definition) || !$this->placed($definition, $parent)) {
                return $this->refuse($node, $definition->name);
            }
            $extension = $this->attach($this->valid($transformed, $claim, $definition, $unresolved), $source, $node, $claim);
            $this->given[] = $extension;
            $unresolved->moveCopies($this->moves);
            $this->moves->claimed($node, $extension);
            if ($extension->children !== [] || $extension->slots !== null || $this->chain->inside()) {
                $this->results[$extension] = new TypedClaimResult($node, $definition->name, $this->chain->link($claim, $nesting));
            }

            return $extension;
        }

        return $node;
    }

    /**
     * C2-X-050: the engine keeps the claimed core node of a transform it refuses, claims below it, and reports it. The
     * claims below run here, so the node the report names is the one the tree keeps.
     */
    private function refuse(Node $node, string $name, ?string $failure = null): Node
    {
        $this->kept[$node] = true;
        $kept = $this->rewriter()->rewrite($node);
        $this->kept[$kept] = true;
        $this->refused[] = new RefusedClaim($kept, $name, $failure);

        return $kept;
    }

    /**
     * Claims the nodes in the result of a claim, or gives back the core node where they are claimed without end.
     */
    private function rewriteResult(BlockExtension|InlineExtension $extension, TypedClaimResult $result): Node
    {
        [$places, $kept] = [$this->places, $this->kept];
        $this->kept = new WeakMap();
        $refused = count($this->refused);
        $given = count($this->given);
        $moves = $this->moves->count();
        $resolves = [$this->claimedInHeading, $this->resolveAgain];
        try {
            $rewritten = $this->chain->read($result->link, $result->name, function () use ($extension): Node {
                if ($this->parented) {
                    $this->places = new SlotPlaces();
                    $this->places->note($extension, $this->slotOrder[$extension->name] ?? []);
                }

                return $this->rewriter()->rewrite($extension);
            });
        } finally {
            $this->places = $places;
            $this->kept = $kept;
        }
        if ($rewritten !== null) {
            return $rewritten;
        }
        array_splice($this->refused, $refused);
        array_splice($this->given, $given);
        $this->moves->rewind($moves);
        $this->moves->kept($result->node);
        [$this->claimedInHeading, $this->resolveAgain] = $resolves;

        return $this->refuse($result->node, $result->name, EndlessClaim::FAILURE);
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

    /**
     * @phpstan-assert-if-true ClaimedNode $node
     */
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
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension $node
     */
    private function conforms(Node $node, Claim $claim, ExtensionDefinition $definition): bool
    {
        $extension = match (true) {
            $claim->form === InlineExtensionForm::Inline && $node instanceof InlineExtension => $node,
            $claim->form !== InlineExtensionForm::Inline && $node instanceof BlockExtension => $node,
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
        // C2-H-087: a part the fallback leaves out, such as a title with a note, was numbered by the parse.
        $this->resolveAgain = $this->resolveAgain || $claimed->built
            || $this->resolvedCount([$claimed->view]) !== $this->resolvedCount($extension->fallback ?? []);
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
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function resolvedCount(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            foreach ($node instanceof Node ? (new NodeWalker($node))->walk() : [] as $inside) {
                $count += (int)$this->resolvedAfter($inside);
            }
        }

        return $count;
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
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param \MarkupCarve\Carve\Ast\Value\BlockExtensionSource|\MarkupCarve\Carve\Ast\Value\InlineExtensionSource $source
     * @param ClaimedNode $claimed
     * @param \MarkupCarve\Carve\Extension\Claim $claim
     *
     * @throws \LogicException
     */
    private function attach(
        BlockExtension|InlineExtension $node,
        BlockExtensionSource|InlineExtensionSource $source,
        Div|CodeBlock|InlineExtension|LeafExtension $claimed,
        Claim $claim,
    ): BlockExtension|InlineExtension {
        $attrs = $claim->form === BlockExtensionForm::Div && $claimed instanceof Div
            ? $claim->divAttrs($claimed->attrs) : $claimed->attrs;
        $node = $attrs === null ? $node : $node->withAttrs($attrs);
        // C2-I-029, C2-X-024: the language is a part of the attribute block too.
        $node = $claimed->lang === null ? $node : $node->withLang($claimed->lang);
        $node = match (true) {
            $node instanceof InlineExtension && $source instanceof InlineExtensionSource => $node->withSource($source),
            $node instanceof BlockExtension && $source instanceof BlockExtensionSource => $node->withSource($source),
            default => throw new LogicException('A ' . $source->form->value . ' source on a ' . $node::class),
        };

        return $node->withPos($claimed->pos);
    }

    /**
     * C2-X-024, C2-X-026: the source record of a claimed node.
     *
     * @throws \LogicException
     * @throws \MarkupCarve\Carve\Extension\UnwritableClaim !
     */
    private function source(
        Node $node,
        BlockExtensionForm|InlineExtensionForm $form,
        string $name,
    ): BlockExtensionSource|InlineExtensionSource {
        return match (true) {
            $node instanceof Div => $this->divSource($node, $name),
            $node instanceof CodeBlock => new BlockExtensionSource(
                BlockExtensionForm::Fence,
                $name,
                $node->value,
                $node->title === null ? null : (new TypedPlainText())->of($this->nodes($node->title)),
                $node->groupLabel,
            ),
            $node instanceof LeafExtension => new BlockExtensionSource(BlockExtensionForm::Leaf, $name, substr(
                rtrim($this->written([new LeafExtension($name, $node->children)]), "\n"),
                strlen($name) + 3,
                -1,
            )),
            $node instanceof InlineExtension => new InlineExtensionSource(InlineExtensionForm::Inline, $name, substr(
                rtrim($this->written([new Paragraph([new InlineExtension($node->children, $name)])]), "\n"),
                strlen($name) + 2,
                -1,
            )),
            default => throw new LogicException('A ' . $form->value . ' claim of a ' . $node::class),
        };
    }

    /**
     * C2-X-024, C2-X-026: the source record of a div; a title other than plain text is recorded as the writer spells it.
     * A transform may hand another node (`Claim::divSourceOf()`): its title and child blocks are read the same way.
     */
    public function divSource(Node $div, string $name): BlockExtensionSource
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
                $written = $this->written([$core]);
                if ($div instanceof Div) {
                    $this->claimLines->noteInner($div, $written);
                }
                [$spelled, $body] = ExtensionSource::divParts($written);

                return new BlockExtensionSource(BlockExtensionForm::Div, $name, $body, $spelled, $this->groupLabelOf($div));
            }
        }
        if ($div instanceof Div) {
            $body = $this->claimLines->bodyOf($div) ?? $this->writtenBody($div, $title);
        } else {
            $body = $this->writtenChildren($div);
        }

        return new BlockExtensionSource(BlockExtensionForm::Div, $name, $body, $text, $this->groupLabelOf($div));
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
     * The body of `$div` written alone; a nest of claimed divs inside it is read from the same lines.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Div $div
     * @param list<\MarkupCarve\Carve\Ast\InlineContent>|null $title
     */
    private function writtenBody(Div $div, ?array $title): string
    {
        $classes = (new ClaimedDivSpelling())->classes($div->attributes()->classes ?? [], $title !== null || $div->groupLabel !== null);
        $written = $this->written([
            new Div($div->children, title: $title, attrs: $classes === [] ? null : new Attributes(classes: $classes)),
        ]);
        $this->claimLines->noteInner($div, $written);

        return ExtensionSource::divParts($written)[1];
    }

    /**
     * The writer's spelling of the `children` of any node, as the engine writes them: inline children are refused.
     */
    private function writtenChildren(Node $node): string
    {
        $decoded = (new ReadonlyInput(positions: false))->subtree($node);

        return $this->claimedSource->of($decoded, $this->linkKeys, $this->openers->layout((new NodeRead())->childList($node)));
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
     * C2-X-026: the canonical spelling of blocks.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     */
    private function written(array $blocks): string
    {
        // The writer reads no positions, which a render parse gives the nodes a claim is handed (`ClaimScope`).
        $tree = (new ReadonlyInput(positions: false))->tree(new Document(array_values($blocks), AstVersion::CURRENT));

        return $this->claimedSource->of($tree, $this->linkKeys, $this->openers->layout($blocks));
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
