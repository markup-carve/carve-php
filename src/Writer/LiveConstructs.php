<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;

/**
 * The constructs of a tree: what the parse gave a meaning.
 *
 * @internal
 */
final class LiveConstructs
{
    /**
     * Types that give no construct of their own: text, breaks, the parts of a construct, and what the parse derives.
     *
     * @var array<string, true>
     */
    private const PLAIN = [
        'document' => true,
        'paragraph' => true,
        'text' => true,
        'soft_break' => true,
        'hard_break' => true,
        'non_breaking_space' => true,
        'smart_punctuation' => true,
        'comment' => true,
        'abbreviation' => true,
        'cell_paragraph' => true,
        'line' => true,
        'list' => true,
        'definition_list' => true,
        'table_head' => true,
        'table_body' => true,
        'table_foot' => true,
        'table_row' => true,
        'table_cell' => true,
        'table_column' => true,
        'caption' => true,
        'caption_number' => true,
        'citation' => true,
        'ruby_pair' => true,
        'section' => true,
        'small_caps' => true,
        'ruby' => true,
    ];

    /**
     * Types that act on the page or take content over.
     *
     * @var array<string, true>
     */
    private const ACTIVE = [
        'raw_block' => true,
        'include' => true,
        'directive' => true,
        'snippet_use' => true,
        'snippet_definition' => true,
        'frontmatter' => true,
        'link_reference_definition' => true,
        'admonition' => true,
        'div' => true,
        'footnote' => true,
        'abbreviation_def' => true,
        'block_extension' => true,
        'inline_extension' => true,
        'leaf_extension' => true,
    ];

    public function __construct(private readonly LiveKeys $keys = new LiveKeys())
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param (\Closure(array<\MarkupCarve\Carve\Ast\Node>): void)|null $list Sees the children of each node.
     * @param array<string> $copied Takes the source that the writer copies for a node, where no node above it has one.
     */
    public function in(Document $tree, ?Closure $list = null, array &$copied = []): LiveWalk
    {
        $walker = new NodeWalker($tree);
        $read = new NodeRead();
        $found = [];
        $starts = [];
        $letters = new LiveLetters();
        $pending = [new LivePlace($tree)];
        $last = null;
        while ($pending !== []) {
            $place = array_pop($pending);
            $node = $place->node;
            $pos = $read->pos($node);
            $range = $pos === null ? $place->range : [$pos->startOffset, $pos->endOffset];
            if ($place->inCell && ($node instanceof HardBreak || $node instanceof SoftBreak)) {
                $place->splitAbove();
            }
            $own = $this->of($place, $range, $pos !== null);
            foreach ($own as $construct) {
                $found[] = $construct;
                $starts[] = $letters->count();
            }
            $letters->enter($place, $own);
            $isCopied = $place->isCopied || $this->addCopied($place, $last, $copied);
            $inCell = $place->inCell || $node instanceof TableCell;
            $below = [];
            /** @var array<\MarkupCarve\Carve\Ast\Node> $title */
            $title = $node->title ?? [];
            foreach ($this->slots($walker->children($node), $read->childList($node), $title) as $name => $children) {
                if ($list !== null) {
                    $list($children);
                }
                // The writer can spell a slot of an extension as its children.
                $isJoined = $name === 'children' || $node instanceof InlineExtension || $node instanceof BlockExtension;
                $slot = $isJoined ? null : $letters->order()->addSlot();
                $runs = $letters->runs($children);
                foreach ($children as $at => $child) {
                    $below[] = new LivePlace($child, $range, $place, $isCopied, $inCell, $runs[$at] ?? '', $slot);
                }
            }
            array_push($pending, ...array_reverse($below));
        }
        $letters->leave(null);

        $placed = array_map(
            static fn (LiveConstruct $construct, int $start): LiveConstruct => $construct->withLetters(
                $letters->behind($start),
                $letters->trail($construct->place),
            ),
            $found,
            $starts,
        );

        return new LiveWalk($placed, $letters->order());
    }

    /**
     * Adds the source that the writer copies for the node at `$place`, if it has one. The sources of inline neighbors read
     * as one.
     *
     * @param \MarkupCarve\Carve\Writer\LivePlace $place
     * @param \MarkupCarve\Carve\Writer\LivePlace|null $last The place of the inline node that gave the last source, if no
     *     other node follows it.
     * @param array<string> $copied
     */
    private function addCopied(LivePlace $place, ?LivePlace &$last, array &$copied): bool
    {
        $source = $this->copiedSource($place->node);
        $before = $last;
        $last = $source === null || $place->node instanceof BlockExtension ? null : $place;
        if ($source === null) {
            return false;
        }
        $copied[] = $last !== null && $before !== null && $before->above === $place->above ? array_pop($copied) . $source : $source;

        return true;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $below The nodes in all slots of a node.
     * @param array<\MarkupCarve\Carve\Ast\Node> $children
     * @param array<\MarkupCarve\Carve\Ast\Node> $title
     *
     * @return array<string, array<\MarkupCarve\Carve\Ast\Node>> The same nodes as children, as a title and as the rest.
     */
    private function slots(array $below, array $children, array $title): array
    {
        if (count($below) === count($children)) {
            return ['children' => $below];
        }
        $names = [];
        foreach (['children' => $children, 'title' => $title] as $name => $listed) {
            foreach ($listed as $child) {
                $names[spl_object_id($child)] = $name;
            }
        }
        $slots = [];
        foreach ($below as $child) {
            $slots[$names[spl_object_id($child)] ?? 'rest'][] = $child;
        }

        return $slots;
    }

    /**
     * The constructs of the node at `$place` alone.
     *
     * @param \MarkupCarve\Carve\Writer\LivePlace $place
     * @param array{int, int}|null $range
     * @param bool $hasOwnRange
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    private function of(LivePlace $place, ?array $range, bool $hasOwnRange): array
    {
        $node = $place->node;
        $type = $node->type();
        $at = [$type, $range, $hasOwnRange, $place];
        $make = static fn (string $key, LivePart $part, bool $acts = true): LiveConstruct => new LiveConstruct($key, $part, $acts, ...$at);
        $found = array_map(static fn (string $key): LiveConstruct => $make($key, LivePart::Attribute), $this->keys->of($node));
        $target = $this->targetKey($node);
        if ($target !== null) {
            $found[] = $make($target, LivePart::Target);
        }
        if ($node instanceof RawInline || $node instanceof RawBlock) {
            $found[] = $make($this->keys->verbatim('raw ' . $node->format, $node->value), LivePart::Raw);
        }
        if ($node instanceof Code) {
            $found[] = $make($this->keys->verbatim('code', $node->value), LivePart::Code, false);
        } elseif (!$node instanceof RawInline && !isset(self::PLAIN[$type->value])) {
            $isActive = isset(self::ACTIVE[$type->value]);
            $key = $isActive ? $this->keys->verbatim($type->value, $this->nameOf($node)) : $type->value;
            $found[] = $make($key, LivePart::Node, $isActive);
        }

        return $found;
    }

    /**
     * What tells an active node from another one of its type.
     */
    private function nameOf(Node $node): string
    {
        $read = new NodeRead();
        foreach (['name', 'path', 'kind', 'href', 'key'] as $field) {
            $name = $read->string($node, $field);
            if ($name !== null) {
                return mb_strtolower($name);
            }
        }

        return '';
    }

    /**
     * The key of a target. A reference that is not resolved has none, an image without a source an empty one.
     */
    private function targetKey(Node $node): ?string
    {
        $target = match (true) {
            $node instanceof Image => $node->src ?? ($node->key === null ? '' : null),
            $node instanceof Link, $node instanceof Autolink, $node instanceof LinkReferenceDefinition => $node->href,
            default => null,
        };

        return $target === null ? null : $this->keys->verbatim($node instanceof Image ? 'image' : 'target', $target);
    }

    /**
     * The authored source that the writer copies for `$node`: it can hold constructs that no node of the tree stands for.
     */
    private function copiedSource(Node $node): ?string
    {
        return match (true) {
            $node instanceof CitationGroup => $node->raw,
            $node instanceof InlineExtension && $node->source !== null => ':' . $node->source->name . '[' . $node->source->body . ']',
            $node instanceof BlockExtension && $node->source !== null => $this->blockSource($node->source),
            default => null,
        };
    }

    private function blockSource(BlockExtensionSource $source): string
    {
        if ($source->form === BlockExtensionForm::Leaf) {
            return '::' . $source->name . '[' . $source->body . "]\n";
        }
        $isDiv = $source->form === BlockExtensionForm::Div;
        $mark = $isDiv ? ':' : '`';
        preg_match_all('/' . $mark . '{3,}/', $source->body, $runs);
        $fence = str_repeat($mark, max(2, 0, ...array_map(strlen(...), $runs[0])) + 1);
        $title = ExtensionSource::titlePart($source->form->value, $source->title) ?? '';

        return $fence . ($isDiv ? ' ' : '') . $source->name . $title . "\n" . $source->body . "\n" . $fence . "\n";
    }
}
