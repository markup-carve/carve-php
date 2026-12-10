<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use LogicException;
use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeData;
use function count;
use function is_string;

/**
 * The node edits the built-in document transforms share on readonly views.
 *
 * @internal
 */
final readonly class ViewEdit
{
    /**
     * @var string
     */
    private const CHROME = '"chrome"';

    public function text(string $value): Text
    {
        return new Text($value);
    }

    /**
     * @param string $href
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     *
     * @return \MarkupCarve\Carve\Ast\Generated\Link
     */
    public function link(string $href, array $children, ?Attributes $attrs = null): Link
    {
        return new Link($children, $href, attrs: $attrs);
    }

    /**
     * The renderer writes no attributes on an autolink, so a transform that sets one turns it into the link it renders
     * as.
     */
    public function asLink(Autolink $node): Link
    {
        return new Link([$this->text($node->text ?? $node->href)], $node->href, attrs: $node->attrs, pos: $node->pos);
    }

    /**
     * The attributes, or null when they hold nothing.
     *
     * @param string|null $id
     * @param array<string> $classes
     * @param array<array{string, string}> $pairs
     *
     * @return \MarkupCarve\Carve\Ast\Value\Attributes|null
     */
    public function attributes(?string $id = null, array $classes = [], array $pairs = []): ?Attributes
    {
        if ($id === null && $classes === [] && $pairs === []) {
            return null;
        }

        return new Attributes($id, $classes === [] ? null : array_values($classes), $pairs === [] ? null : array_values($pairs));
    }

    /**
     * Render chrome a transform inserted, such as a section number, marked under the name of its extension.
     *
     * @template T of \MarkupCarve\Carve\Ast\Attributed
     *
     * @param T $node
     * @param string $owner
     *
     * @return T
     */
    public function chrome(Attributed $node, string $owner): Attributed
    {
        return $node->withData(new NodeData([$owner => new JsonValue(self::CHROME)]));
    }

    public function isChrome(Node $node): bool
    {
        if (!$node instanceof Attributed) {
            return false;
        }
        foreach ($node->nodeData()->items ?? [] as $value) {
            if ($value instanceof JsonValue && $value->json === self::CHROME) {
                return true;
            }
        }

        return false;
    }

    /**
     * A namespaced data entry with a string value added to the node's data.
     *
     * @template T of \MarkupCarve\Carve\Ast\Attributed
     *
     * @param T $node
     * @param string $key
     * @param string $value
     *
     * @return T
     */
    public function withDataString(Attributed $node, string $key, string $value): Attributed
    {
        $items = $node->nodeData()->items ?? [];
        $items[$key] = new JsonValue(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $node->withData(new NodeData($items));
    }

    /**
     * The string values of the node's namespaced data.
     *
     * @return array<string, string>
     */
    public function dataStrings(Node $node): array
    {
        if (!$node instanceof Attributed) {
            return [];
        }
        $out = [];
        foreach ($node->nodeData()->items ?? [] as $key => $value) {
            if ($value instanceof JsonValue && str_starts_with($value->json, '"')) {
                $decoded = json_decode($value->json, false, 2, JSON_THROW_ON_ERROR);
                if (is_string($decoded)) {
                    $out[$key] = $decoded;
                }
            }
        }

        return $out;
    }

    public function headingId(Heading $heading): ?string
    {
        return $heading->attrs->id ?? $heading->generatedId;
    }

    /**
     * C2-X-055 allocates generated ids again over the final view, from the edited text; a transform that edits the
     * text of a heading keeps its id by writing it as the heading's id.
     */
    public function pinned(Heading $heading): Heading
    {
        if ($heading->attrs?->id !== null || $heading->generatedId === null) {
            return $heading;
        }

        $attrs = $heading->attrs === null ? new Attributes($heading->generatedId) : $heading->attrs->withId($heading->generatedId);

        return $heading->withAttrs($attrs);
    }

    /**
     * Sets a pair of the attributes, replacing an authored key of any case (HTML attribute names fold case).
     *
     * @template T of \MarkupCarve\Carve\Ast\Attributed
     *
     * @param T $node
     * @param string $name
     * @param string $value
     *
     * @return T
     */
    public function withPair(Attributed $node, string $name, string $value): Attributed
    {
        $attrs = $node->attributes();
        $pairs = array_values(array_filter($attrs->keyValues ?? [], static fn (array $p): bool => strtolower($p[0]) !== $name));
        $pairs[] = [$name, $value];

        return $node->withAttrs(new Attributes($attrs?->id, $attrs?->classes, $pairs));
    }

    public function pairOf(Attributed $node, string $name): ?string
    {
        foreach ($node->attributes()->keyValues ?? [] as [$key, $value]) {
            if (strtolower($key) === $name) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\Attributed
     *
     * @param T $node
     * @param string $name
     *
     * @return T
     */
    public function withoutPair(Attributed $node, string $name): Attributed
    {
        $attrs = $node->attributes();
        if ($attrs === null) {
            return $node;
        }
        $pairs = $attrs->keyValues ?? [];
        $kept = array_values(array_filter($pairs, static fn (array $p): bool => strtolower($p[0]) !== $name));
        if (count($kept) === count($pairs)) {
            return $node;
        }

        return $node->withAttrs($this->attributes($attrs->id, $attrs->classes ?? [], $kept));
    }

    /**
     * C2-X-054: a node the transform inserts or marks is declared on the view.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $view
     * @param string $name
     * @param list<string> $slots
     *
     * @return \MarkupCarve\Carve\Ast\Generated\Document
     */
    public function declared(Document $view, string $name, array $slots = []): Document
    {
        $declared = $view->extensions ?? [];
        foreach ($declared as $entry) {
            if ($entry->name === $name) {
                return $view;
            }
        }
        $declared[] = new DocumentExtensionsItem($name, false, '1', $slots);

        return $view->withExtensions($declared);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function cloned(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item instanceof Text ? $item : clone $item;
        }

        return $out;
    }

    /**
     * The values of a child list as nodes.
     *
     * @param array<object> $items
     *
     * @throws \LogicException A value that is no node.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function nodes(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item instanceof Node ? $item : throw new LogicException('A child list holds a value that is not a node');
        }

        return $out;
    }

    /**
     * The values of a list as block content.
     *
     * @param array<object> $items
     *
     * @throws \LogicException A value that is no block.
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function blocks(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item instanceof BlockContent ? $item : throw new LogicException('A block list holds a value that is no block');
        }

        return $out;
    }

    /**
     * The values of a list as inline content.
     *
     * @param array<object> $items
     *
     * @throws \LogicException A value that is no inline.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function inlines(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item instanceof InlineContent ? $item : throw new LogicException('An inline list holds a value that is no inline');
        }

        return $out;
    }

    /**
     * Copies in which every node but plain text is a new object: the render resolves uses by node identity, so a view
     * holds each such node once.
     *
     * @template T of object
     *
     * @param list<T> $nodes
     *
     * @throws \LogicException
     *
     * @return list<T>
     */
    public function copies(array $nodes): array
    {
        $fresh = new ChildListRewriter($this->cloned(...));
        $out = [];
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                throw new LogicException('A child list holds a value that is not a node');
            }
            $copied = $fresh->rewrite($node instanceof Text ? $node : clone $node);
            if (!$copied instanceof $node) {
                throw new LogicException('A copy changed its kind');
            }
            $out[] = $copied;
        }

        return $out;
    }
}
