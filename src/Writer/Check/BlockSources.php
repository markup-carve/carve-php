<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\ExtensionSource;
use MarkupCarve\Carve\Writer\RecordRead;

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
        [$caption, $read] = [self::caption($expected), self::caption($actual)];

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
        $cores = $w->extensionCores[$expected] ??= self::cores($w, $source, self::classes($expected->field('attrs')));

        return in_array(self::print($read), $cores, true);
    }

    /**
     * The prints of the core block that `$source` reads back as. A registered matcher may claim the whole source, or a block in
     * it, only at its place or with its attributes, so the reading with the matchers and the one without them both count.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param array<mixed> $source
     * @param list<string> $classes
     *
     * @return list<string>
     */
    private static function cores(WriterState $w, array $source, array $classes): array
    {
        $spelling = self::spelling($source, $classes);
        if ($spelling === null) {
            return [];
        }
        $registered = $w->options;
        $readings = [$registered];
        if (($registered['extensions'] ?? []) !== []) {
            $readings[] = ['extensions' => []] + $registered;
        }
        $cores = [];
        try {
            foreach ($readings as $options) {
                $w->options = $options;
                $blocks = Compare::parseChunk($w, $spelling)->children();
                $core = count($blocks) === 1 ? $blocks[0]->toArray() : [];
                if (self::isNamed($core, $source['name'] ?? null)) {
                    $cores[] = self::print($core);
                }
            }
        } finally {
            $w->options = $registered;
        }

        return $cores;
    }

    /**
     * The caption that is written behind the source of an extension, or that of a parsed block.
     */
    public static function caption(Node $node): ?Node
    {
        $source = $node->kind === NodeType::BlockExtension ? $node->field('source') : null;
        if (is_array($source) && ($source['form'] ?? null) === 'fence') {
            return (new KindSlots())->caption($node);
        }

        return ($node->slot('caption') ?? [])[0] ?? null;
    }

    /**
     * @param array<mixed> $source
     * @param list<string> $classes
     */
    private static function spelling(array $source, array $classes): ?string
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
        $run = self::run($form === 'div' ? ':' : '`', $body);
        $label = is_string($source['groupLabel'] ?? null) ? " [{$source['groupLabel']}]" : '';
        $end = $body !== '' && !str_ends_with($body, "\n") ? "\n" : '';

        $text = $run . ($form === 'div' ? ' ' : '') . $name . $title . $label . "\n" . $body . $end . $run . "\n";

        return (new RecordRead($form, $classes, $text))->source;
    }

    /**
     * A run longer than each one that stands alone on a line of `$body` (`BareFenceRuns`), found without a list of its lines.
     */
    private static function run(string $mark, string $body): string
    {
        $longest = 2;
        $at = 0;
        while (preg_match('/^[ \t]*+(' . $mark . '{3,}+)[ \t]*+$/m', $body, $found, PREG_OFFSET_CAPTURE, $at) === 1) {
            $longest = max($longest, strlen($found[1][0]));
            $at = $found[0][1] + strlen($found[0][0]);
        }

        return str_repeat($mark, $longest + 1);
    }

    /**
     * @return list<string>
     */
    private static function classes(mixed $attrs): array
    {
        $classes = is_array($attrs) && is_array($attrs['classes'] ?? null) ? $attrs['classes'] : [];

        return array_values(array_filter($classes, is_string(...)));
    }

    /**
     * @param array<mixed> $block
     * @param mixed $name
     */
    private static function isNamed(array $block, mixed $name): bool
    {
        return is_string($name) && match ($block['type'] ?? null) {
            NodeType::CodeBlock => ($block['syntax'] ?? null) === $name,
            NodeType::LeafExtension => ($block['name'] ?? null) === $name,
            NodeType::Admonition, NodeType::Directive => ($block['kind'] ?? null) === $name,
            NodeType::Div => in_array($name, self::classes($block['attrs'] ?? null), true),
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
