<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node as ReadonlyNode;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\ExtensionSource;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\RecordRead;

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

    private NodeRead $read;

    public function __construct(private WriterState $w)
    {
        $this->read = new NodeRead();
    }

    public function readBack(Node $expected, Node $actual): bool
    {
        if (!$this->sameBlock($expected, $actual)) {
            return false;
        }
        [$caption, $read] = [$this->caption($expected), $this->caption($actual)];

        return $caption === null || $read === null ? $caption === $read : Compare::treesEqual($caption, $read);
    }

    /**
     * Whether `$actual` is the core block of the source of `$expected`, without a look at the captions.
     */
    public function sameBlock(Node $expected, Node $actual): bool
    {
        $extension = $expected->readonly();
        if (!$extension instanceof BlockExtension || !$this->isNamed($actual->readonly(), $this->read->sourceName($extension))) {
            return false;
        }
        $cores = $this->w->extensionCores[$expected] ??= $this->cores($extension);

        return in_array($this->print($actual), $cores, true);
    }

    /**
     * The caption that is written behind the source of an extension, or that of a parsed block.
     */
    public function caption(Node $node): ?Node
    {
        if ($this->read->sourceForm($node->readonly()) === 'fence') {
            return (new KindSlots())->caption($node);
        }

        return ($node->slot('caption') ?? [])[0] ?? null;
    }

    /**
     * The prints of the core block that the source of `$extension` reads back as. A registered matcher may claim the whole
     * source, or a block in it, only at its place or with its attributes, so the reading with the matchers and the one
     * without them both count.
     *
     * @return list<string>
     */
    private function cores(BlockExtension $extension): array
    {
        $spelling = $this->spelling($extension);
        if ($spelling === null) {
            return [];
        }
        $registered = $this->w->options;
        $readings = [$registered];
        if (($registered['extensions'] ?? []) !== []) {
            $readings[] = ['extensions' => []] + $registered;
        }
        $cores = [];
        try {
            foreach ($readings as $options) {
                $this->w->options = $options;
                $blocks = Compare::parseChunk($this->w, $spelling)->children();
                if (count($blocks) === 1 && $this->isNamed($blocks[0]->readonly(), $this->read->sourceName($extension))) {
                    $cores[] = $this->print($blocks[0]);
                }
            }
        } finally {
            $this->w->options = $registered;
        }

        return $cores;
    }

    private function spelling(BlockExtension $extension): ?string
    {
        $form = $this->read->sourceForm($extension);
        $name = $this->read->sourceName($extension);
        $body = $this->read->sourceBody($extension);
        if ($form === null || $name === null || $body === null) {
            return null;
        }
        if ($form === 'leaf') {
            return "::{$name}[{$body}]\n";
        }
        $title = ExtensionSource::titlePart($form, $this->read->sourceTitle($extension));
        if ($title === null) {
            return null;
        }
        $run = $this->run($form === 'div' ? ':' : '`', $body);
        $groupLabel = $this->read->sourceGroupLabel($extension);
        $label = $groupLabel === null ? '' : " [{$groupLabel}]";
        $end = $body !== '' && !str_ends_with($body, "\n") ? "\n" : '';
        $text = $run . ($form === 'div' ? ' ' : '') . $name . $title . $label . "\n" . $body . $end . $run . "\n";

        return (new RecordRead($form, $this->read->classes($extension), $text))->source;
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

    private function isNamed(?ReadonlyNode $block, ?string $name): bool
    {
        return $name !== null && match (true) {
            $block instanceof CodeBlock => $block->syntax === $name,
            $block instanceof LeafExtension => $block->name === $name,
            $block instanceof Admonition, $block instanceof Directive => $block->kind->value === $name,
            $block instanceof Div => in_array($name, $this->read->classes($block), true),
            default => false,
        };
    }

    private function print(Node $block): string
    {
        return TreeEquality::fingerprint(array_diff_key($block->toArray(), self::HOST_FIELDS));
    }
}
