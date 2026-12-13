<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Writer\Writer;
use Throwable;
use UnexpectedValueException;

/**
 * C2-H-186: a form carrier is kept only when its written form reads back with its key.
 *
 * @internal
 */
final class ReferenceForms
{
    /**
     * Remove the importer's temporary carrier ids from a tree used by another reader.
     *
     * @param array<mixed> $values
     */
    public static function strip(array &$values): void
    {
        foreach ($values as &$value) {
            if (!is_array($value)) {
                continue;
            }
            unset($value['_referenceFormCarrier']);
            self::strip($value);
        }
        unset($value);
    }

    /**
     * @param-out array<array<string, mixed>> $children
     *
     * @param array<array<string, mixed>> $children
     * @param bool $sourceForms
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    public static function spell(array &$children, ImportContext $context, bool $sourceForms): void
    {
        if ($context->referenceForms === []) {
            return;
        }
        if ($sourceForms) {
            $clean = $children;
            self::strip($clean);
            $children = self::checkedBlocks($clean);

            return;
        }
        $defined = [];
        foreach ($children as $child) {
            if (
                ($child['type'] ?? null) === 'link_reference_definition'
                && is_string($child['key'] ?? null)
            ) {
                $defined[$child['key']] = true;
            }
        }
        $found = [];
        self::collect($children, $found);
        $found = array_filter($found, static fn (array $node): bool => ($node['refForm'] ?? null) !== 'full');
        $spelled = self::statuses($found, $defined);
        $fixed = [];
        $inlined = [];
        // A reference split at the line ends of a stanza is one element.
        $reported = [];
        foreach ($found as $candidate) {
            $id = $candidate['_referenceFormCarrier'] ?? null;
            $form = $candidate['refForm'] ?? null;
            if (!is_int($id) || !is_string($form) || !isset($context->referenceForms[$id]) || $spelled[$id]) {
                continue;
            }
            $element = $context->referenceForms[$id];
            if (ReferenceKeys::unspellable(J::str($candidate, 'key'))) {
                $inlined[$id] = $element;

                continue;
            }
            if (!isset($reported[spl_object_id($element)])) {
                $context->ignoredCarrier(
                    $element,
                    'data-carve-ref-' . $form,
                    'the text does not spell the key as a ' . $form . ' reference',
                );
            }
            $reported[spl_object_id($element)] = true;
            $fixed[$id] = true;
        }
        $applied = $children;
        InlinedReferences::apply($applied, $inlined, $context);
        self::apply($applied, $fixed);
        $children = self::checkedBlocks($applied);
    }

    /**
     * A comment-starting reference key around a nested link cannot be written with its source form.
     *
     * @param array<mixed> $values
     *
     * @throws \UnexpectedValueException
     */
    public static function inlineNestedLinks(array &$values): void
    {
        $converted = [];
        $titles = [];
        foreach ($values as $value) {
            if (
                is_array($value) && ($value['type'] ?? null) === 'link_reference_definition'
                && is_string($value['key'] ?? null) && is_string($value['tooltip'] ?? null)
            ) {
                $titles[$value['key']] = $value['tooltip'];
            }
        }
        self::inlineNestedLinkNodes($values, $converted, $titles);
        if ($converted === []) {
            return;
        }
        $used = [];
        self::collectKeys($values, $used);
        $kept = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new UnexpectedValueException('A reference form changed a block into a scalar');
            }
            $key = $value['key'] ?? null;
            if (
                ($value['type'] ?? null) === 'link_reference_definition' && is_string($key)
                && isset($converted[$key]) && !isset($used[$key])
            ) {
                continue;
            }
            $kept[] = $value;
        }
        $values = self::checkedBlocks($kept);
    }

    /**
     * @param array<mixed> $values
     * @param array<array-key, true> $converted
     * @param array<string, string> $titles
     */
    private static function inlineNestedLinkNodes(array &$values, array &$converted, array $titles): void
    {
        foreach ($values as &$value) {
            if (!is_array($value)) {
                continue;
            }
            if (
                ($value['type'] ?? null) === 'link' && isset($value['refForm'], $value['href'], $value['key'])
                && preg_match('/^%%(?:\s|$)/u', $value['key']) === 1
                && self::hasNestedLink($value['children'] ?? [])
            ) {
                $converted[$value['key']] = true;
                if (isset($titles[$value['key']])) {
                    $value['tooltip'] = $titles[$value['key']];
                }
                unset($value['refForm'], $value['key'], $value['namespace']);
            }
            self::inlineNestedLinkNodes($value, $converted, $titles);
        }
        unset($value);
    }

    /**
     * @param array<mixed> $values
     */
    private static function hasNestedLink(array $values): bool
    {
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            if (($value['type'] ?? null) === 'link' || self::hasNestedLink($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $values
     * @param array<string, true> $used
     */
    private static function collectKeys(array $values, array &$used): void
    {
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            if (in_array($value['type'] ?? null, ['link', 'image'], true) && is_string($value['key'] ?? null)) {
                $used[$value['key']] = true;
            }
            self::collectKeys($value, $used);
        }
    }

    /**
     * The collapsed and shortcut references among the nodes whose written form does not read back with its key.
     *
     * @param array<string, array<mixed>> $nodes
     *
     * @return array<string, true> The keys of those nodes.
     */
    public static function unspelled(array $nodes): array
    {
        $unspelled = self::unreadableKeys($nodes);
        // Only the definitions of a batch are written with it, so the read-back stays linear.
        foreach (array_chunk(array_diff_key($nodes, $unspelled), 16, true) as $batch) {
            $defined = array_fill_keys(array_filter(array_column($batch, 'key'), is_string(...)), true);
            foreach (array_combine(array_keys($batch), self::readBack(array_values($batch), $defined)) as $id => $spelled) {
                if (!$spelled) {
                    $unspelled[$id] = true;
                }
            }
        }

        return $unspelled;
    }

    /**
     * The references whose key, read as a label, gives another text. No written label can fold to such a key, and reading
     * it back would start the writer's repair, which costs about twenty times as much.
     *
     * @param array<string, array<mixed>> $nodes
     *
     * @return array<string, true>
     */
    private static function unreadableKeys(array $nodes): array
    {
        $source = '';
        foreach ($nodes as $node) {
            $source .= ($node['type'] === 'image' ? 'a ![' : 'a [') . (is_string($node['key']) ? $node['key'] : '') . "](/)\n\n";
        }
        $blocks = $nodes === [] ? [] : Carve::parse($source, positions: false)->children;
        if (count($blocks) !== count($nodes)) {
            return [];
        }
        $unreadable = [];
        foreach (array_combine(array_keys($nodes), $blocks) as $id => $block) {
            $text = self::authoredText($nodes[$id]);
            $read = $block instanceof Paragraph ? $block->children[1] ?? null : null;
            if (
                $text === null
                || !($read instanceof Link || $read instanceof Image)
                || $read->type()->value !== $nodes[$id]['type']
                || self::readText($read) !== $text
            ) {
                $unreadable[$id] = true;
            }
        }

        return $unreadable;
    }

    /**
     * @param array<mixed> $node
     */
    private static function authoredText(array $node): ?string
    {
        $child = is_array($node['children'] ?? null) ? $node['children'][0] ?? null : null;
        $text = is_array($child) ? $child['value'] ?? null : $node['alt'] ?? null;

        return is_string($text) ? Chars::fold($text) : null;
    }

    private static function readText(Link|Image $node): ?string
    {
        if ($node instanceof Image) {
            return $node->alt === null ? null : Chars::fold($node->alt);
        }
        $text = self::literal($node->children[0] ?? null);

        return $text !== null && count($node->children) < 2 ? Chars::fold($text) : null;
    }

    /**
     * The `value` of an inline node that holds one.
     */
    private static function literal(?InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof Comment, $node instanceof CriticComment,
            $node instanceof LiteralInline, $node instanceof Math, $node instanceof RawInline => $node->value,
            default => null,
        };
    }

    /**
     * Preserve the tree's top-level node shape after its temporary fields have been removed.
     *
     * @param array<mixed> $values
     *
     * @throws \UnexpectedValueException
     *
     * @return array<array<string, mixed>>
     */
    public static function checkedBlocks(array $values): array
    {
        $blocks = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new UnexpectedValueException('A reference form changed a block into a scalar');
            }
            $block = [];
            foreach ($value as $key => $field) {
                if (!is_string($key)) {
                    throw new UnexpectedValueException('A reference form changed a block field key');
                }
                $block[$key] = $field;
            }
            $blocks[] = $block;
        }

        return $blocks;
    }

    /**
     * @param array<array<mixed>> $found
     * @param array<string, true> $defined
     *
     * @return array<int, bool>
     */
    private static function statuses(array $found, array $defined): array
    {
        $status = [];
        $tested = [];
        $ids = [];
        foreach ($found as $candidate) {
            $id = $candidate['_referenceFormCarrier'] ?? null;
            if (!is_int($id)) {
                continue;
            }
            $known = self::simpleSpelling($candidate, $defined);
            if ($known === null) {
                $tested[] = $candidate;
                $ids[] = $id;
            } else {
                $status[$id] = $known;
            }
        }
        foreach (self::readBack($tested, $defined) as $index => $spelled) {
            $status[$ids[$index]] = $spelled;
        }

        return $status;
    }

    /**
     * @param array<mixed> $values
     * @param array<array<mixed>> $found
     */
    public static function collect(array $values, array &$found): void
    {
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            if (isset($value['_referenceFormCarrier'])) {
                $found[] = $value;
            }
            self::collect($value, $found);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, true> $defined
     */
    private static function simpleSpelling(array $node, array $defined): ?bool
    {
        $key = $node['key'] ?? null;
        if (!is_string($key)) {
            return null;
        }
        // C2-H-185: an attribute block can make a shortcut a span, so only the read-back decides; behind `[]` it attaches.
        $attributed = isset($node['attrs']) || isset($node['lang']) || isset($node['dir']);
        if ($attributed && ($node['refForm'] ?? null) !== 'collapsed') {
            return null;
        }
        if (($node['refForm'] ?? null) === 'shortcut' && !isset($defined[$key])) {
            return false;
        }
        $image = ($node['type'] ?? null) === 'image';
        $label = $image ? ($node['alt'] ?? null) : self::exactLabel($node['children'] ?? null);
        if (!is_string($label) || ($image && !self::exactText($label))) {
            return null;
        }

        return $label === $key || Chars::fold($label) === $key;
    }

    /**
     * @param mixed $children
     */
    private static function exactLabel(mixed $children): ?string
    {
        if (!is_array($children) || count($children) !== 1 || !is_array($children[0] ?? null)) {
            return null;
        }
        $child = $children[0];
        if (($child['type'] ?? null) === 'text') {
            $value = $child['value'] ?? null;

            return is_string($value) && self::exactText($value) ? $value : null;
        }

        return self::exactWrapped($child);
    }

    /**
     * @param array<string, mixed> $child
     */
    private static function exactWrapped(array $child): ?string
    {
        $mark = match ($child['type'] ?? null) {
            'strong' => '*',
            'emphasis' => '/',
            default => null,
        };
        if ($mark === null || isset($child['attrs']) || isset($child['lang']) || isset($child['dir'])) {
            return null;
        }
        $inner = $child['children'] ?? null;
        if (!is_array($inner) || count($inner) !== 1 || !is_array($inner[0] ?? null)) {
            return null;
        }
        $text = $inner[0];
        $value = ($text['type'] ?? null) === 'text' ? ($text['value'] ?? null) : null;

        return is_string($value) && self::exactText($value) ? $mark . $value . $mark : null;
    }

    private static function exactText(string $value): bool
    {
        return preg_match('/^[\p{L}\p{N}]+(?: [\p{L}\p{N}]+)*$/uD', $value) === 1;
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private static function probe(array $node): array
    {
        $common = ['key' => $node['key'], 'namespace' => 'link', 'refForm' => $node['refForm']]
            + array_intersect_key($node, ['attrs' => true, 'lang' => true, 'dir' => true]);
        if ($node['type'] === 'image') {
            return ['type' => 'image'] + array_intersect_key($node, ['alt' => true]) + $common;
        }

        return ['type' => 'link', 'children' => $node['children']] + $common;
    }

    /**
     * @param array<array<mixed>> $nodes
     * @param array<string, true> $defined
     *
     * @return array<bool>
     */
    private static function readBack(array $nodes, array $defined): array
    {
        $spelled = [];
        foreach (array_chunk($nodes, 16) as $batch) {
            array_push($spelled, ...self::readBatch($batch, $defined));
        }

        return $spelled;
    }

    /**
     * @param array<array<mixed>> $nodes
     * @param array<string, true> $defined
     *
     * @return array<bool>
     */
    private static function readBatch(array $nodes, array $defined): array
    {
        try {
            $blocks = [];
            foreach ($nodes as $node) {
                $blocks[] = [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a '], self::probe($node),
                    ],
                ];
            }
            foreach (array_keys($defined) as $key) {
                $blocks[] = ['type' => 'link_reference_definition', 'key' => $key, 'namespace' => 'link', 'href' => '/'];
            }
            self::strip($blocks);
            $document = ['type' => 'document', 'astVersion' => AstVersion::CURRENT, 'children' => $blocks];
            $written = Writer::writeWithDiagnostics(TypedTree::consumeArray($document));
            $lost = self::losses($written->diagnostics);
            $read = Carve::parse($written->source, positions: false)->children;
            if (count($read) !== count($blocks)) {
                throw new UnexpectedValueException('Probe blocks merged');
            }
            $spelled = [];
            foreach ($nodes as $index => $node) {
                $inline = $read[$index] instanceof Paragraph ? $read[$index]->children[1] ?? null : null;
                $spelled[] = !isset($lost[$index])
                    && ($inline instanceof Link || $inline instanceof Image)
                    && $inline->type()->value === $node['type']
                    && $inline->key === $node['key']
                    && $inline->refForm?->value === $node['refForm'];
            }

            return $spelled;
        } catch (Throwable) {
            if (count($nodes) === 1) {
                return [false];
            }
            $spelled = [];
            foreach ($nodes as $node) {
                $spelled[] = self::readBack([$node], $defined)[0];
            }

            return $spelled;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @throws \UnexpectedValueException
     *
     * @return array<int, true>
     */
    private static function losses(array $diagnostics): array
    {
        $lost = [];
        foreach ($diagnostics as $entry) {
            if (preg_match('~^/children/(\d+)(?:/|$)~', $entry->path ?? '', $match) !== 1) {
                throw new UnexpectedValueException('Loss outside a probe');
            }
            $lost[(int)$match[1]] = true;
        }

        return $lost;
    }

    /**
     * @param array<mixed> $values
     * @param array<int, true> $fixed
     */
    private static function apply(array &$values, array $fixed): void
    {
        foreach ($values as &$value) {
            if (!is_array($value)) {
                continue;
            }
            $id = $value['_referenceFormCarrier'] ?? null;
            if (is_int($id)) {
                unset($value['_referenceFormCarrier']);
                if (isset($fixed[$id])) {
                    $value['refForm'] = 'full';
                }
            }
            $children = $value['children'] ?? null;
            $only = ($value['type'] ?? null) === 'paragraph' && !isset($value['role'])
                && is_array($children) && count($children) === 1 ? $children[0] : null;
            $onlyId = is_array($only) ? ($only['_referenceFormCarrier'] ?? null) : null;
            if (
                is_array($only) && ($only['type'] ?? null) === 'image'
                && ($only['refForm'] ?? null) === 'shortcut' && is_int($onlyId) && isset($fixed[$onlyId])
                && (!is_string($only['alt'] ?? null) || !str_contains($only['alt'], "\n"))
            ) {
                $value['role'] = 'image';
            }
            self::apply($value, $fixed);
        }
        unset($value);
    }
}
