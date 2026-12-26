<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\ExtensionSource;

/**
 * C2-X-023: without its matcher, the source form of a block extension reads back as a core block. The comparison takes that
 * block for the extension (carve-js `sourceCoreEquivalent`).
 *
 * @internal
 */
final class BlockSources
{
    /**
     * The fields that are written and reported apart from the source form (C2-X-027).
     *
     * @var array<string, true>
     */
    private const HOST_FIELDS = ['pos' => true, 'attrs' => true, 'lang' => true, 'dir' => true, 'caption' => true];

    public static function readBack(WriterState $w, Node $expected, Node $actual): bool
    {
        if (!self::sameBlock($w, $expected, $actual)) {
            return false;
        }
        [$caption, $read] = [(new KindSlots())->caption($expected), (new KindSlots())->caption($actual)];

        return $caption === null || $read === null ? $caption === $read : Compare::treesEqual($caption, $read);
    }

    /**
     * Whether `$actual` is the core block of the source of `$expected`, without a look at the captions.
     */
    public static function sameBlock(WriterState $w, Node $expected, Node $actual): bool
    {
        if ($expected->kind !== NodeType::BlockExtension || $actual->kind === NodeType::BlockExtension) {
            return false;
        }
        $source = $expected->field('source');
        $source = is_array($source) ? $source : [];
        $read = $actual->toArray();
        if (!self::isNamed($read, $source['name'] ?? null)) {
            return false;
        }
        $core = $w->extensionCores[$expected] ??= self::core($w, $source);

        return $core !== '' && $core === self::print($read);
    }

    /**
     * The print of the core block that `$source` reads back as, empty where it reads as something else.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param array<mixed> $source
     */
    private static function core(WriterState $w, array $source): string
    {
        $spelling = self::spelling($source);
        $blocks = $spelling === null ? [] : Compare::parseChunk($w, $spelling)->children();
        $core = count($blocks) === 1 ? $blocks[0]->toArray() : [];

        return self::isNamed($core, $source['name'] ?? null) ? self::print($core) : '';
    }

    /**
     * @param array<mixed> $source
     */
    private static function spelling(array $source): ?string
    {
        ['form' => $form, 'name' => $name, 'body' => $body] = $source + ['form' => null, 'name' => null, 'body' => null];
        if (!is_string($form) || !is_string($name) || !is_string($body)) {
            return null;
        }
        if ($form === 'leaf') {
            return "::{$name}[{$body}]\n";
        }
        $title = ExtensionSource::titlePart($form, $source['title'] ?? null);
        if ($title === null) {
            return null;
        }
        $mark = $form === 'div' ? ':' : '`';
        preg_match_all('/' . $mark . '{3,}/', $body, $runs);
        $run = str_repeat($mark, max([2, ...array_map(strlen(...), $runs[0])]) + 1);
        $label = is_string($source['groupLabel'] ?? null) ? " [{$source['groupLabel']}]" : '';
        $end = $body !== '' && !str_ends_with($body, "\n") ? "\n" : '';

        return $run . ($form === 'div' ? ' ' : '') . $name . $title . $label . "\n" . $body . $end . $run . "\n";
    }

    /**
     * @param array<mixed> $block
     * @param mixed $name
     */
    private static function isNamed(array $block, mixed $name): bool
    {
        $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];

        return is_string($name) && match ($block['type'] ?? null) {
            NodeType::CodeBlock => ($block['syntax'] ?? null) === $name,
            NodeType::LeafExtension => ($block['name'] ?? null) === $name,
            NodeType::Admonition, NodeType::Directive => ($block['kind'] ?? null) === $name,
            NodeType::Div => in_array($name, is_array($attrs['classes'] ?? null) ? $attrs['classes'] : [], true),
            default => false,
        };
    }

    /**
     * @param array<mixed> $block
     */
    private static function print(array $block): string
    {
        return TreeEquality::fingerprint(array_diff_key($block, self::HOST_FIELDS));
    }
}
