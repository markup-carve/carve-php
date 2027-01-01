<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Placement;
use MarkupCarve\Carve\Writer\ClaimedDivSpelling;
use MarkupCarve\Carve\Writer\ExtensionSource;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function strlen;

/**
 * C2-X-005: the pass that claims core nodes after the core parse and replaces each with the node its transform gives.
 *
 * @internal
 */
final class Extensions
{
    /**
     * The node type each matcher form can claim; no other node is offered to a transform.
     *
     * @var array<string, string>
     */
    private const CLAIMED_TYPES = [
        'div' => 'div',
        'fence' => 'code_block',
        'inline' => 'inline_extension',
        'leaf' => 'leaf_extension',
    ];

    /**
     * The definitions with a transform, by the node type they claim, in declaration order.
     *
     * @var array<string, array<\MarkupCarve\Carve\Extension\ExtensionDefinition>>
     */
    private array $claimants = [];

    private ?TreeEncoder $encoder = null;

    private ?ClaimReplay $replay = null;

    private readonly ClaimChain $chain;

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     * @param \Closure(\MarkupCarve\Carve\Node): string $body The canonical spelling of the blocks of a div (C2-X-026).
     * @param \MarkupCarve\Carve\Diagnostics\Findings|null $findings
     * @param array<string, string> $texts
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    private function __construct(
        private array $definitions,
        private Closure $body,
        private ?Findings $findings,
        private array $texts,
        private ?array $quotes,
    ) {
        $this->chain = new ClaimChain();
        foreach ($definitions as $definition) {
            $type = self::CLAIMED_TYPES[$definition->matcher?->form->value ?? ''] ?? null;
            if ($type !== null && $definition->transform !== null) {
                $this->claimants[$type][] = $definition;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     * @param \Closure(\MarkupCarve\Carve\Node): string $body
     * @param \MarkupCarve\Carve\Diagnostics\Findings|null $findings Where a refused transform is noted.
     * @param string|null $source The main source, for the positions of a claimed node read as a readonly node.
     * @param \MarkupCarve\Carve\Extension\ClaimReplay|null $replay
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     *
     * @return void
     */
    public static function apply(
        Node $doc,
        array $definitions,
        Closure $body,
        ?Findings $findings = null,
        ?string $source = null,
        ?ClaimReplay $replay = null,
        ?array $quotes = null,
    ): void {
        if ($definitions === []) {
            return;
        }
        $pass = new self($definitions, $body, $findings, $source === null ? [] : ['' => $source] + $doc->includeSources, $quotes);
        $pass->replay = $replay;
        $pass->replaceIn($doc);
        $used = [];
        $pass->used($doc, $used);
        if ($used === []) {
            return;
        }
        ksort($used, SORT_STRING);
        $declarations = [];
        foreach ($used as $name => $version) {
            $declarations[] = ['name' => $name, 'version' => $version, 'required' => false, 'slots' => $pass->slotsOf($name)];
        }
        $doc->f['extensions'] = $declarations;
    }

    /**
     * A deep copy of a node and the nodes inside it.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function copy(Node $node): Node
    {
        $copies = [];
        $linked = [];
        $out = self::copyNode($node, $copies, $linked);
        $placement = new Placement();
        foreach ($linked as $copy) {
            $origin = $copy->layout['snippetOriginScope'] ?? null;
            if (is_int($origin) && isset($copies[$origin])) {
                $copy->layout['snippetOriginScope'] = spl_object_id($copies[$origin]);
            }
            $placement->remap($copy, $copies);
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int, \MarkupCarve\Carve\Node> $copies The copy of each node, by the object id of the node.
     * @param array<\MarkupCarve\Carve\Node> $linked The copies that link to another node of the tree.
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function copyNode(Node $node, array &$copies, array &$linked): Node
    {
        $out = clone $node;
        // A caller may have edited `type` on the tree it hands in; the copy reads the kind of its current type.
        if ($out->kind?->value !== $out->type) {
            $out->kind = NodeType::tryFrom($out->type);
        }
        $copies[spl_object_id($node)] = $out;
        $layout = $out->layout;
        $isLinked = $layout !== [] && (
            is_int($layout['snippetOriginScope'] ?? null) || isset($layout[Placement::STANDS_FOR]) || isset($layout[Placement::REPLACES])
        );
        if ($isLinked) {
            $linked[] = $out;
        }
        if ($node->children !== null) {
            foreach ($node->children as $i => $child) {
                $out->children[$i] = self::copyNode($child, $copies, $linked);
            }
        }
        foreach ($node->f as $key => $value) {
            $out->f[$key] = self::copyValue($value, $copies, $linked);
        }

        return $out;
    }

    /**
     * Whether two trees hold the same values node for node. A value this cannot compare, such as a shared object, counts
     * as different.
     *
     * @param \MarkupCarve\Carve\Node $a
     * @param \MarkupCarve\Carve\Node $b
     *
     * @return bool
     */
    public static function same(Node $a, Node $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if ($a->type !== $b->type || array_keys($a->f) !== array_keys($b->f) || !self::sameValue($a->children, $b->children)) {
            return false;
        }
        foreach ($a->f as $key => $value) {
            if (!self::sameValue($value, $b->f[$key])) {
                return false;
            }
        }

        $sameLayout = $a->layout === $b->layout;
        if (!$sameLayout) {
            // A copy never shares its placement links with its original.
            $ownLayout = $a->layout;
            $otherLayout = $b->layout;
            unset($ownLayout[Placement::STANDS_FOR], $ownLayout[Placement::REPLACES]);
            unset($otherLayout[Placement::STANDS_FOR], $otherLayout[Placement::REPLACES]);
            $sameLayout = $ownLayout === $otherLayout;
        }

        // Not get_object_vars(): PHP keeps the property table it builds on every node it reads.
        return $a->start === $b->start && $a->end === $b->end && $a->ownStart === $b->ownStart
            && $a->lines === $b->lines && $a->file === $b->file && $a->includeChain === $b->includeChain
            && $a->noteDefinition === $b->noteDefinition && $a->linkDefinition === $b->linkDefinition
            && $a->slotView === $b->slotView && $a->sourceName === $b->sourceName
            && $sameLayout
            && $a->includeSources === $b->includeSources && $a->treePos === $b->treePos;
    }

    /**
     * C2-X-024: the attributes of the claimed div without its name class.
     *
     * @param \MarkupCarve\Carve\Node $div
     *
     * @return \MarkupCarve\Carve\Attrs|null
     */
    public static function remainingAttrs(Node $div): ?Attrs
    {
        $attrs = $div->attrs();
        if (!$attrs instanceof Attrs) {
            return null;
        }
        $out = clone $attrs;
        $out->classes = array_slice($attrs->classes, 1);

        return $out->id === null && $out->classes === [] && $out->pairs === [] ? null : $out;
    }

    private static function sameValue(mixed $a, mixed $b): bool
    {
        if ($a instanceof Node) {
            return $b instanceof Node && self::same($a, $b);
        }
        if ($a instanceof Attrs) {
            return $b instanceof Attrs && get_object_vars($a) === get_object_vars($b);
        }
        if (is_array($a)) {
            if (!is_array($b) || array_keys($a) !== array_keys($b)) {
                return false;
            }
            foreach ($a as $key => $item) {
                if (!self::sameValue($item, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return !is_object($a) && $a === $b;
    }

    /**
     * @param mixed $value
     * @param array<int, \MarkupCarve\Carve\Node> $copies
     * @param array<\MarkupCarve\Carve\Node> $linked
     *
     * @return mixed
     */
    private static function copyValue(mixed $value, array &$copies, array &$linked): mixed
    {
        if ($value instanceof Node) {
            return self::copyNode($value, $copies, $linked);
        }
        if ($value instanceof Attrs) {
            return clone $value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::copyValue($item, $copies, $linked);
            }
        }

        return $value;
    }

    /**
     * C2-X-016: every core node outside a claimed node stays; the fallback of an extension node is not claimed again.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    private function replaceIn(Node $node): void
    {
        if ($node->kind === NodeType::Text) {
            return;
        }
        if (isset($node->f['title'])) {
            $node->f['title'] = $this->replaceValue($node->f['title']);
        }
        if ($node->children !== null) {
            foreach ($node->children as $i => $child) {
                $node->children[$i] = $this->replace($child, null);
            }
        }
        foreach ($node->f as $key => $value) {
            if (self::skipsField($node, $key)) {
                continue;
            }
            if ($value instanceof Node || is_array($value) && Walk::nests($value)) {
                $node->f[$key] = $this->replaceValue($value);
            }
        }
        $slots = $node->f['slots'] ?? null;
        if (!is_array($slots) || !in_array($node->kind, [NodeType::BlockExtension, NodeType::InlineExtension], true)) {
            return;
        }
        $name = PlainText::str($node->f['name'] ?? '');
        $out = [];
        foreach ($slots as $slot => $list) {
            $out[$slot] = [];
            foreach (PlainText::nodes($list) as $child) {
                $out[$slot][] = $this->replace($child, ['name' => $name, 'slot' => (string)$slot]);
            }
        }
        $node->f['slots'] = $out;
    }

    private function replaceValue(mixed $value): mixed
    {
        if ($value instanceof Node) {
            return $this->replace($value, null);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->replaceValue($item);
            }
        }

        return $value;
    }

    private static function skipsField(Node $node, string $key): bool
    {
        return $key === 'title' || $key === 'slots' || $key === 'fallback' || isset(Walk::OPAQUE[$key])
            || $key === 'caption' && $node->kind === NodeType::IncludeNode && $node->children !== null;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array{name: string, slot: string}|null $parent
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function replace(Node $node, ?array $parent): Node
    {
        $site = null;
        foreach ($this->claimants[$node->type] ?? [] as $definition) {
            $transform = $definition->transform;
            $site ??= new EngineClaimSite($node, $this->texts, $this->encoder ??= new TreeEncoder(), $this->divSource(...));
            try {
                $claim = $this->claim($node, $definition, $site);
            } catch (UnwritableClaim $thrown) {
                $this->noteFailed($node, $definition->name, $thrown->getMessage());

                break;
            }
            if ($transform === null || $claim === null) {
                continue;
            }
            if ($this->chain->repeats($claim)) {
                break;
            }
            $isEndless = $this->placed($definition, $parent) && $this->chain->failed($definition->name, $claim);
            $call = $isEndless ? new ClaimRecord($transform, $claim, failure: EndlessClaim::FAILURE)
                : $this->called($transform, $claim, $site);
            if ($call->failure !== null) {
                $this->noteFailed($node, $definition->name, $call->failure);

                break;
            }
            $typed = $call->result;
            if ($typed === null) {
                continue;
            }
            $nesting = $this->chain->nesting($typed, $site);
            $transformed = $nesting === null ? null : $this->validated($site->engineOf($typed), $claim, $definition, $parent);
            if ($nesting === null || $transformed === null) {
                $this->findings?->add(
                    'extension-fallback-rendered',
                    $node,
                    $node->file,
                    message: RefusedClaim::message($definition->name, null),
                );

                break;
            }
            $this->attach($transformed, $claim, $node);
            if ($this->replaceInResult($transformed, $this->chain->link($claim, $nesting), $node, $definition->name)) {
                return $transformed;
            }

            break;
        }
        $this->replaceIn($node);

        return $node;
    }

    /**
     * The transformed node with core fallbacks, or null for one that is no valid result.
     *
     * @param \MarkupCarve\Carve\Node $transformed
     * @param \MarkupCarve\Carve\Extension\Claim $claim
     * @param \MarkupCarve\Carve\Extension\ExtensionDefinition $definition
     * @param array{name: string, slot: string}|null $parent
     */
    private function validated(Node $transformed, Claim $claim, ExtensionDefinition $definition, ?array $parent): ?Node
    {
        (new EngineCoreFallbacks())->lower($transformed);

        return $this->valid($transformed, $claim, $definition, $parent) ? $transformed : null;
    }

    /**
     * Claims the nodes in the result of a claim. False if they are claimed without end, which is noted at `$node`.
     */
    private function replaceInResult(Node $transformed, ClaimLink $link, Node $node, string $name): bool
    {
        if (($transformed->children ?? []) === [] && !isset($transformed->f['slots']) && !$this->chain->inside()) {
            $this->replaceIn($transformed);

            return true;
        }
        $noted = $this->findings?->count() ?? 0;
        $read = $this->chain->read($link, $name, function () use ($transformed): Node {
            $this->replaceIn($transformed);

            return $transformed;
        });
        if ($read !== null) {
            return true;
        }
        $this->findings?->rewind($noted);
        $this->noteFailed($node, $name, EndlessClaim::FAILURE);

        return false;
    }

    private function noteFailed(Node $node, string $name, string $failure): void
    {
        $this->findings?->add('extension-transform-failed', $node, $node->file, message: RefusedClaim::message($name, $failure));
    }

    /**
     * The transform's call for the claim, or the one the typed pass made that fell back before this one.
     */
    private function called(ClaimTransform $transform, Claim $claim, EngineClaimSite $site): ClaimRecord
    {
        $record = $this->replay?->next($transform, $claim);
        if ($record === null) {
            return (new ClaimRecord($transform, $claim))->called();
        }
        $site->adopt($record->claim->typedNode());

        return $record;
    }

    private function claim(Node $node, ExtensionDefinition $definition, EngineClaimSite $site): ?Claim
    {
        $matcher = $definition->matcher;
        if ($matcher === null) {
            return null;
        }
        $name = $matcher->name;
        if (!self::matches($node, $matcher->form->value, $name)) {
            return null;
        }
        $source = match ($matcher->form) {
            BlockExtensionForm::Div => $this->divSource($node, $name),
            BlockExtensionForm::Fence => $this->fenceSource($node, $name),
            BlockExtensionForm::Leaf => new BlockExtensionSource(BlockExtensionForm::Leaf, $name, $this->leafBody($node, $name)),
            InlineExtensionForm::Inline => new InlineExtensionSource(InlineExtensionForm::Inline, $name, $this->inlineBody($node, $name)),
        };

        return new Claim($matcher->form, $name, $source, $site, $this->quotes);
    }

    private static function matches(Node $node, string $form, string $name): bool
    {
        return match ($form) {
            'div' => $node->kind === NodeType::Div && $node->sourceName === $name,
            'fence' => $node->kind === NodeType::CodeBlock && ($node->f['syntax'] ?? null) === $name,
            'inline' => $node->kind === NodeType::InlineExtension && ($node->f['name'] ?? null) === $name,
            'leaf' => $node->kind === NodeType::LeafExtension && ($node->f['name'] ?? null) === $name,
            default => false,
        };
    }

    /**
     * C2-X-026: the canonical spelling of an inline extension's content, from the core node written without attributes.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $name
     *
     * @return string
     */
    private function inlineBody(Node $node, string $name): string
    {
        $core = new Node('inline_extension', $node->children ?? []);
        $core->f['name'] = $name;
        $written = ($this->body)(new Node('div', [new Node('paragraph', [$core])]));

        return substr(rtrim($written, "\n"), strlen($name) + 2, -1);
    }

    /**
     * C2-X-026: the label of a leaf extension as its core node writes it, without attributes.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $name
     *
     * @return string
     */
    private function leafBody(Node $node, string $name): string
    {
        $core = new Node('leaf_extension', $node->children ?? []);
        $core->f['name'] = $name;
        $written = ($this->body)(new Node('div', [$core]));

        return substr(rtrim($written, "\n"), strlen($name) + 3, -1);
    }

    /**
     * C2-X-024, C2-X-026: the source record of a div: its name, the canonical spelling of its blocks and title, and its label.
     *
     * @param \MarkupCarve\Carve\Node $div
     * @param string $name
     *
     * @return \MarkupCarve\Carve\Ast\Value\BlockExtensionSource
     */
    public function divSource(Node $div, string $name): BlockExtensionSource
    {
        $title = $div->f['title'] ?? null;
        $text = is_array($title) ? self::plainTitle($title) : null;
        if ($div->kind !== NodeType::Div && (!is_array($title) || $text !== null)) {
            return self::described(BlockExtensionForm::Div, $name, ($this->body)($div), $text, $div);
        }
        $core = new Node(NodeType::Div->value, $div->children ?? []);
        if (is_array($title)) {
            $core->f['title'] = $title;
        }
        $classes = (new ClaimedDivSpelling())->classes($div->attrs()->classes ?? [], is_array($title) || isset($div->f['groupLabel']));
        if ($classes !== []) {
            $core->f['attrs'] = new Attrs();
            $core->f['attrs']->classes = $classes;
        }
        $holder = new Node('div', [$core]);
        $holder->file = $div->file;
        [$spelled, $body] = ExtensionSource::divParts(($this->body)($holder));

        return self::described(BlockExtensionForm::Div, $name, $body, is_array($title) ? ($text ?? $spelled) : null, $div);
    }

    /**
     * C2-X-024: the title of a fence is text.
     *
     * @param \MarkupCarve\Carve\Node $fence
     * @param string $name
     *
     * @return \MarkupCarve\Carve\Ast\Value\BlockExtensionSource
     */
    private function fenceSource(Node $fence, string $name): BlockExtensionSource
    {
        $title = $fence->f['title'] ?? null;

        return self::described(
            BlockExtensionForm::Fence,
            $name,
            $fence->value(),
            is_array($title) ? PlainText::of(PlainText::nodes($title), quotes: $this->quotes) : null,
            $fence,
        );
    }

    private static function described(
        BlockExtensionForm $form,
        string $name,
        string $body,
        ?string $title,
        Node $node,
    ): BlockExtensionSource {
        $label = $node->f['groupLabel'] ?? null;

        return new BlockExtensionSource($form, $name, $body, $title, is_string($label) ? $label : null);
    }

    /**
     * The source record as the engine node's `source` field holds it.
     *
     * @return array<string, string>
     */
    private static function record(BlockExtensionSource|InlineExtensionSource $source): array
    {
        $record = ['form' => $source->form->value, 'name' => $source->name, 'body' => $source->body];
        if ($source->title !== null) {
            $record['title'] = $source->title;
        }
        if ($source->groupLabel !== null) {
            $record['groupLabel'] = $source->groupLabel;
        }

        return $record;
    }

    /**
     * A title whose text is its spelling, or null.
     *
     * @param array<mixed> $title
     *
     * @return string|null
     */
    private static function plainTitle(array $title): ?string
    {
        $first = $title[0] ?? null;
        if ($title === []) {
            return '';
        }
        $text = count($title) === 1 && $first instanceof Node && $first->kind === NodeType::Text ? $first->value() : '';

        return ExtensionSource::isPlainTitle($text) ? $text : null;
    }

    /**
     * C2-X-015: a definition with a parent claims only an item of that extension slot.
     *
     * @param \MarkupCarve\Carve\Extension\ExtensionDefinition $definition
     * @param array{name: string, slot: string}|null $parent
     */
    private function placed(ExtensionDefinition $definition, ?array $parent): bool
    {
        $own = $definition->parent;

        return $own === null || $parent !== null && $own->name === $parent['name'] && $own->slot === $parent['slot'];
    }

    /**
     * C2-X-015, C2-X-018: one extension node of the claimed role, with the declared name and version, in the slot its
     * declaration names, whose fallback holds no extension node.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Extension\Claim $claim
     * @param \MarkupCarve\Carve\Extension\ExtensionDefinition $definition
     * @param array{name: string, slot: string}|null $parent
     *
     * @return bool
     */
    private function valid(Node $node, Claim $claim, ExtensionDefinition $definition, ?array $parent): bool
    {
        $type = $claim->form === InlineExtensionForm::Inline ? 'inline_extension' : 'block_extension';
        $name = $node->f['name'] ?? null;
        if ($node->type !== $type || $name !== $definition->name || ($node->f['version'] ?? null) !== $definition->version) {
            return false;
        }

        if (!$this->placed($definition, $parent)) {
            return false;
        }
        $fallback = $node->f['fallback'] ?? [];

        return !is_array($fallback) || !self::holdsExtension($fallback);
    }

    /**
     * C2-X-022: whether an extension node is among the nodes or anywhere inside them.
     *
     * @param array<mixed> $nodes
     *
     * @return bool
     */
    private static function holdsExtension(array $nodes): bool
    {
        $pending = [$nodes];
        while ($pending !== []) {
            foreach (array_pop($pending) as $value) {
                if (is_array($value)) {
                    $pending[] = $value;

                    continue;
                }
                if (!$value instanceof Node) {
                    continue;
                }
                if ($value->kind === NodeType::InlineExtension || $value->kind === NodeType::BlockExtension) {
                    return true;
                }
                if ($value->children !== null) {
                    $pending[] = $value->children;
                }
                $pending[] = array_diff_key($value->f, Walk::OPAQUE);
            }
        }

        return false;
    }

    private function attach(Node $node, Claim $claim, Node $claimed): void
    {
        $node->f['source'] = self::record($claim->source);
        $attrs = $claim->form === BlockExtensionForm::Div ? self::remainingAttrs($claimed) : $claimed->attrs();
        if ($attrs instanceof Attrs) {
            $node->f['attrs'] = $attrs;
        }
        if (isset($claimed->f['lang'])) {
            // C2-I-029, C2-X-024: the language is a part of the attribute block too.
            $node->f['lang'] = $claimed->f['lang'];
        }
        $node->start = $claimed->start;
        $node->end = $claimed->end;
        $node->file = $claimed->file;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string> $used
     *
     * @return void
     */
    private function used(Node $node, array &$used): void
    {
        if ($node->kind === NodeType::Text) {
            return;
        }
        $name = $node->f['name'] ?? null;
        if (is_string($name) && str_contains($name, '.') && is_string($node->f['version'] ?? null)) {
            $used[$name] = $node->f['version'];
        }
        if (isset($node->f['title'])) {
            $this->usedValue($node->f['title'], $used);
        }
        foreach ($node->children ?? [] as $child) {
            $this->used($child, $used);
        }
        foreach ($node->f as $key => $value) {
            if (self::skipsField($node, $key)) {
                continue;
            }
            if ($value instanceof Node || is_array($value) && Walk::nests($value)) {
                $this->usedValue($value, $used);
            }
        }
        foreach (is_array($node->f['slots'] ?? null) ? $node->f['slots'] : [] as $list) {
            foreach (PlainText::nodes($list) as $child) {
                $this->used($child, $used);
            }
        }
    }

    /**
     * @param mixed $value
     * @param array<string, string> $used
     */
    private function usedValue(mixed $value, array &$used): void
    {
        if ($value instanceof Node) {
            $this->used($value, $used);
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                $this->usedValue($item, $used);
            }
        }
    }

    /**
     * @param string $name
     *
     * @return array<string>
     */
    private function slotsOf(string $name): array
    {
        foreach ($this->definitions as $definition) {
            if ($definition->name === $name) {
                return $definition->slots;
            }
        }

        return [];
    }
}
