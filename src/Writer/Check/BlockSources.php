<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\ExtensionSource;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\RecordRead;
use MarkupCarve\Carve\Writer\Writer;

/**
 * C2-X-023: without its matcher, the source form of a block extension reads back as a core block. The comparison takes that
 * block for the extension (carve-js `sourceCoreEquivalent`). Built per use: kept on the state, it would keep the state alive.
 *
 * @internal
 */
final readonly class BlockSources
{
    /**
     * The fields that are written and reported apart from the source form (C2-X-027).
     *
     * @var array<string, true>
     */
    private const HOST_FIELDS = ['pos' => true, 'attrs' => true, 'lang' => true, 'dir' => true, 'caption' => true];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param bool $hard Whether the blocks stand in a div with hard breaks, which holds for the divs in it too (C2-A-068).
     * @param bool $lowered Whether the nodes stand in a fallback, which has a span for an inline extension (C2-X-022).
     */
    public function __construct(private WriterState $w, private bool $hard = false, private bool $lowered = false)
    {
    }

    public function readBack(Node $expected, Node $actual): bool
    {
        if (!$expected->readonly() instanceof BlockExtension) {
            return $this->holdsReadBack($expected, $actual);
        }
        if (!$this->sameBlock($expected, $actual)) {
            return false;
        }
        [$caption, $read] = [$this->caption($expected), $this->caption($actual)];

        return $caption === null || $read === null ? $caption === $read : Compare::treesEqual($caption, $read);
    }

    /**
     * Whether two containers differ only in the extensions in them.
     */
    private function holdsReadBack(Node $expected, Node $actual): bool
    {
        $blocks = $expected->children();
        $read = $actual->children();
        if ($expected->kind !== $actual->kind || count($blocks) !== count($read) || !$this->holdsExtension($blocks)) {
            return false;
        }
        $apart = ['pos' => true, 'children' => true];
        if (!TreeEquality::equal(array_diff_key($expected->toArray(), $apart), array_diff_key($actual->toArray(), $apart))) {
            return false;
        }
        $inner = !$this->hard && $this->isHardDiv($expected) ? new self($this->w, true, $this->lowered) : $this;
        foreach ($blocks as $at => $block) {
            if (!Compare::treesEqual($block, $read[$at]) && !$inner->readBack($block, $read[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $blocks
     */
    private function holdsExtension(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (
                $block->readonly() instanceof BlockExtension
                || (!$block->readonly() instanceof InlineContent && $this->holdsExtension($block->children()))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the claimed block `$actual` holds the caption of its core block.
     */
    private function holdsCaption(Node $actual, Node $core): bool
    {
        [$caption, $read] = [$this->caption($core), $this->caption($actual)];

        return $caption === null || $read === null
            ? $caption === $read
            : (new self($this->w, $this->hard, true))->sameNode($caption, $read);
    }

    /**
     * Whether `$actual` is the core block of the source of `$expected`, without a look at the captions.
     */
    public function sameBlock(Node $expected, Node $actual): bool
    {
        $extension = $expected->readonly();

        return $extension instanceof BlockExtension && $extension->source !== null
            && $this->isNamed($actual, $extension->source->name)
            && $this->isCoreOf($expected, $extension, $extension->source, $actual);
    }

    private function isCoreOf(Node $view, BlockExtension $extension, BlockExtensionSource $source, Node $actual): bool
    {
        $classes = (new NodeRead())->classes($extension);
        $hard = $this->hard || in_array(RecordRead::HARD_BREAKS, $classes, true);
        $spellings = $this->spellings($source, $classes);
        $known = $this->w->extensionCores[$view] ?? [];
        $print = $this->print($actual);
        foreach ($spellings as $at => $spelling) {
            $known[$at] ??= $this->prints($spelling, $source->name);
            $this->w->extensionCores[$view] = $known;
            if (in_array($print, $known[$at], true)) {
                return true;
            }
        }
        if (!$this->hasMatchers()) {
            return false;
        }
        foreach ($spellings as $spelling) {
            $core = $this->reading($spelling, $source->name, false);
            if ($core !== null && (new self($this->w, $hard))->sameNode($core, $actual, self::HOST_FIELDS)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The caption that is written behind the source of an extension, or that of a parsed block.
     */
    public function caption(Node $node): ?Node
    {
        $block = $node->readonly();
        if ($block instanceof BlockExtension && $block->source?->form === BlockExtensionForm::Fence) {
            return (new KindSlots())->caption($node);
        }

        return ($node->slot('caption') ?? [])[0] ?? null;
    }

    /**
     * The prints of the core block that `$spelling` reads back as. A registered matcher may claim the whole source, or a block
     * in it, only at its place or with its attributes, so the reading with the matchers and the one without them both count.
     *
     * @return list<string>
     */
    private function prints(string $spelling, string $name): array
    {
        $readings = [$this->reading($spelling, $name, true)];
        if ($this->hasMatchers()) {
            $readings[] = $this->reading($spelling, $name, false);
        }

        return array_map($this->print(...), array_values(array_filter($readings)));
    }

    /**
     * The one block that `$spelling` reads as, with or without the registered matchers, if it is the core block `$name`.
     */
    private function reading(string $spelling, string $name, bool $matchers): ?Node
    {
        $blocks = $this->blocks($spelling, $matchers);

        return count($blocks) === 1 && $this->isNamed($blocks[0], $name) ? $blocks[0] : null;
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function blocks(string $text, bool $matchers): array
    {
        $registered = $this->w->options;
        if (!$matchers) {
            $this->w->options = ['extensions' => []] + $registered;
        }
        try {
            return Compare::parseChunk($this->w, $text)->children();
        } finally {
            $this->w->options = $registered;
        }
    }

    /**
     * Whether `$actual` differs from `$core`, a reading without matchers, only in the blocks and inline extensions that a
     * matcher claimed at their place.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $core
     * @param \MarkupCarve\Carve\Writer\Check\Node $actual
     * @param array<string, true> $apart The fields to leave out.
     */
    private function sameNode(Node $core, Node $actual, array $apart = ['pos' => true]): bool
    {
        if (Compare::treesEqual($core, $actual)) {
            return true;
        }
        $claimed = $actual->readonly();
        if ($claimed instanceof BlockExtension) {
            return $claimed->source !== null && $this->sameBlock($actual, $core)
                && $this->holdsCaption($actual, $core)
                && $this->sameHost($actual, $core, $core->readonly() instanceof Div ? $claimed->source->name : null);
        }
        $inline = $core->readonly();
        if ($claimed instanceof InlineExtension && $claimed->source !== null && $inline instanceof InlineExtension) {
            return $this->isInlineCore($claimed->source, $inline) && $this->sameHost($actual, $core);
        }
        if (!$this->hard && $this->isHardDiv($core)) {
            return (new self($this->w, true, $this->lowered))->sameNode($core, $actual, $apart);
        }
        if ($this->lowered && $inline instanceof InlineExtension && $claimed instanceof Span) {
            return $this->sameHost($core, $actual, 'ext-' . $inline->name) && $this->sameLists($core, $actual, ['pos' => true]);
        }

        return TreeEquality::equal(array_diff_key($core->fieldMap(), $apart), array_diff_key($actual->fieldMap(), $apart))
            && $this->sameLists($core, $actual, $apart);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $core
     * @param \MarkupCarve\Carve\Writer\Check\Node $actual
     * @param array<string, true> $apart
     */
    private function sameLists(Node $core, Node $actual, array $apart): bool
    {
        $slots = array_diff_key($core->slotLists(), $apart);
        $read = array_diff_key($actual->slotLists(), $apart);
        if (array_keys($slots) !== array_keys($read)) {
            return false;
        }
        foreach ($slots as $name => $nodes) {
            if (count($nodes) !== count($read[$name])) {
                return false;
            }
            foreach ($nodes as $at => $node) {
                if (!$this->sameNode($node, $read[$name][$at])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether two nodes have the same attributes, language and direction, where `$other` has `$name` as a class before those
     * of `$node`.
     */
    private function sameHost(Node $node, Node $other, ?string $name = null): bool
    {
        $classes = (new NodeRead())->classes($node->readonly());

        return $this->host($node, $name === null ? $classes : [$name, ...$classes])
            === $this->host($other, (new NodeRead())->classes($other->readonly()));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param array<string> $classes
     */
    private function host(Node $node, array $classes): string
    {
        $fields = array_intersect_key($node->toArray(), ['attrs' => true, 'lang' => true, 'dir' => true]);
        $attrs = is_array($fields['attrs'] ?? null) ? $fields['attrs'] : [];

        return TreeEquality::fingerprint(['attrs' => ['classes' => $classes] + $attrs] + $fields);
    }

    /**
     * C2-X-026: whether `$core` spells as the recorded body, written as `TypedClaims` writes it. A reading of the body would
     * miss the breaks and comments of its place.
     */
    private function isInlineCore(InlineExtensionSource $source, InlineExtension $core): bool
    {
        $paragraph = new Paragraph([new InlineExtension($core->children, $core->name)]);
        $tree = (new ReadonlyInput(positions: false))->tree(new Document([$paragraph], AstVersion::CURRENT));
        $blocks = is_array($tree['children'] ?? null) ? $tree['children'] : [];

        return Writer::writeBlocks($blocks, ['linkKeys' => $this->w->linkKeys]) === ":{$source->name}[{$source->body}]\n";
    }

    public function isHardDiv(Node $node): bool
    {
        return $node->kind === NodeType::Div
            && in_array(RecordRead::HARD_BREAKS, (new NodeRead())->classes($node->readonly()), true);
    }

    private function hasMatchers(): bool
    {
        return ($this->w->options['extensions'] ?? []) !== [];
    }

    /**
     * The source form, and for a div in a div with hard breaks also the one with these breaks.
     *
     * @param \MarkupCarve\Carve\Ast\Value\BlockExtensionSource $source
     * @param array<string> $classes
     *
     * @return list<string>
     */
    private function spellings(BlockExtensionSource $source, array $classes): array
    {
        $spelling = $this->spelling($source);
        if ($spelling === null) {
            return [];
        }
        $form = $source->form->value;
        $own = (new RecordRead($form, $classes, $spelling))->source;
        if (!$this->hard) {
            return [$own];
        }
        $inherited = (new RecordRead($form, [RecordRead::HARD_BREAKS], $spelling))->source;

        return $own === $inherited ? [$own] : [$own, $inherited];
    }

    private function spelling(BlockExtensionSource $source): ?string
    {
        if ($source->form === BlockExtensionForm::Leaf) {
            return "::{$source->name}[{$source->body}]\n";
        }
        $title = ExtensionSource::titlePart($source->form->value, $source->title);
        if ($title === null) {
            return null;
        }
        $isDiv = $source->form === BlockExtensionForm::Div;
        $run = $this->run($isDiv ? ':' : '`', $source->body);
        $label = $source->groupLabel !== null ? " [{$source->groupLabel}]" : '';
        $end = $source->body !== '' && !str_ends_with($source->body, "\n") ? "\n" : '';

        return $run . ($isDiv ? ' ' : '') . $source->name . $title . $label . "\n" . $source->body . $end . $run . "\n";
    }

    /**
     * A run longer than each one that stands alone on a line of `$body` (`BareFenceRuns`), found without a list of its lines.
     */
    private function run(string $mark, string $body): string
    {
        $longest = 2;
        $at = 0;
        while (preg_match('/^[ \t]*+(' . $mark . '{3,}+)[ \t]*+$/m', $body, $found, PREG_OFFSET_CAPTURE, $at) === 1) {
            $longest = max($longest, strlen($found[1][0]));
            $at = $found[0][1] + strlen($found[0][0]);
        }

        return str_repeat($mark, $longest + 1);
    }

    private function isNamed(Node $node, string $name): bool
    {
        $block = $node->readonly();

        return match (true) {
            $block instanceof CodeBlock => $block->syntax === $name,
            $block instanceof LeafExtension => $block->name === $name,
            $block instanceof Admonition, $block instanceof Directive => $block->kind->value === $name,
            $block instanceof Div => in_array($name, (new NodeRead())->classes($block), true),
            default => false,
        };
    }

    private function print(Node $block): string
    {
        return TreeEquality::fingerprint(array_diff_key($block->toArray(), self::HOST_FIELDS));
    }
}
