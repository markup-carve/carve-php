<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Extension\Output\Content;
use MarkupCarve\Carve\Html\BlankedDestinations;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;
use Throwable;
use function is_string;

/**
 * The host services of the engine render path: each readonly node a renderer hands back is the engine node it came
 * from.
 *
 * @internal
 */
final class TypedRenderHelpers implements HostServices
{
    /**
     * @param \Closure(array<\MarkupCarve\Carve\Node>, int): string $blocks
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $inlines
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $plainText
     * @param \Closure(\MarkupCarve\Carve\Node, bool, bool, string|null): array<array{0: string, 1: string|null}> $attributes
     * @param \Closure(string, array<string>|null): string $nextId
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $writtenText
     * @param \Closure(string, \MarkupCarve\Carve\Node, string): void $report
     * @param \MarkupCarve\Carve\Json\TypedNodeMap $map
     * @param \MarkupCarve\Carve\Html\BlankedDestinations $blanked
     */
    public function __construct(
        private readonly Closure $blocks,
        private readonly Closure $inlines,
        private readonly Closure $plainText,
        private readonly Closure $attributes,
        private readonly Closure $nextId,
        private readonly Closure $writtenText,
        private readonly Closure $report,
        private readonly TypedNodeMap $map,
        public readonly BlankedDestinations $blanked,
    ) {
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    public function attributes(TypedNode $node, bool $block, bool $bare, ?string $style): array
    {
        $engine = $this->map->mapped($node) ?? $this->overlay($node) ?? $this->map->engineNode($this->shell($node));
        $pairs = ($this->attributes)($engine, $block, $bare, $style);

        return $this->blanked->attributes($pairs, $engine->attrs());
    }

    /**
     * A copy of a parsed node with its own attributes, `lang` and `dir` over the engine node of the original: the
     * fields `attributes()` reads, without converting the subtree.
     */
    private function overlay(TypedNode $node): ?Node
    {
        $origin = $this->map->origin($node);
        $vars = get_object_vars($node);
        $attributes = $vars['attrs'] ?? null;
        if ($origin === null || ($attributes !== null && !$attributes instanceof Attributes)) {
            return null;
        }
        $engine = clone $origin;
        unset($engine->f['attrs'], $engine->f['lang'], $engine->f['dir']);
        if ($attributes instanceof Attributes) {
            $attrs = new Attrs();
            $attrs->id = $attributes->id;
            $attrs->classes = $attributes->classes ?? [];
            foreach ($attributes->keyValues ?? [] as [$key, $value]) {
                $attrs->pairs[] = [$key, $value];
            }
            $engine->f['attrs'] = $attrs;
        }
        foreach (['lang', 'dir'] as $field) {
            $value = $vars[$field] ?? null;
            $value = $value instanceof Dir ? $value->value : $value;
            if (is_string($value)) {
                $engine->f[$field] = $value;
            }
        }

        return $engine;
    }

    /**
     * A node the renderer built itself, as a `withAttrs()` copy, without its subtree: its attributes read only its own
     * fields, and converting the subtree would cost a full tree conversion per call.
     */
    private function shell(TypedNode $node): TypedNode
    {
        try {
            foreach (['withChildren' => [], 'withFallback' => [], 'withSlots' => null] as $method => $empty) {
                if (method_exists($node, $method)) {
                    $copy = $node->{$method}($empty);
                    if ($copy instanceof TypedNode) {
                        $node = $copy;
                    }
                }
            }
        } catch (Throwable) {
            // A kind that needs its children keeps them.
        }

        return $node;
    }

    /**
     * The core HTML of a content node.
     */
    public function content(Content $content): string
    {
        $nodes = $this->engine($content->nodes);

        return $content->block ? ($this->blocks)($nodes, $content->depth) : ($this->inlines)($nodes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function plainText(array $nodes): string
    {
        return ($this->plainText)($this->engine($nodes));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function writtenText(array $nodes): string
    {
        return ($this->writtenText)($this->engine($nodes));
    }

    public function holdsSnippet(TypedNode $node): bool
    {
        $layout = $this->map->engineNode($node)->layout;

        return isset($layout['snippetCarrier']) || isset($layout['snippetWrapper']);
    }

    public function reportCoreOutput(string $name, TypedNode $at, string $message): void
    {
        ($this->report)($name, $this->map->engineNode($at), $message);
    }

    /**
     * @param string $prefix
     * @param array<string>|null $writtenSuffixes
     */
    public function nextId(string $prefix, ?array $writtenSuffixes): string
    {
        return ($this->nextId)($prefix, $writtenSuffixes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function engine(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            // Every content node class is a readonly node too.
            if ($node instanceof TypedNode) {
                $out[] = $this->map->engineNode($node);
            }
        }

        return $out;
    }
}
