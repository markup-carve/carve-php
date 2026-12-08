<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Content;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\InvalidOutput;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Json\TypedTree;
use Throwable;

/**
 * C2-X-083: the JSON spelling of an output node, as the conformance corpus writes it, read into the typed nodes.
 */
final class OutputJson
{
    /**
     * @param mixed $value A JSON value decoded into arrays.
     *
     * @throws \MarkupCarve\Carve\Extension\Output\InvalidOutput When the value is not an output node.
     *
     * @return \MarkupCarve\Carve\Extension\Output\OutputNode
     */
    public static function read(mixed $value): OutputNode
    {
        if (!is_array($value)) {
            throw new InvalidOutput('not an output node');
        }

        return match ($value['type'] ?? null) {
            'element' => new Element(
                self::string($value, 'name'),
                array_map(self::attribute(...), self::list($value, 'attributes')),
                array_map(self::read(...), self::list($value, 'children')),
            ),
            'text' => new Text(self::string($value, 'value')),
            'fragment' => new Fragment(array_map(self::read(...), self::list($value, 'children', false))),
            'content' => self::content($value),
            'raw' => new Raw(self::string($value, 'html')),
            default => throw new InvalidOutput('not an output node'),
        };
    }

    /**
     * @param array<mixed> $value
     */
    private static function content(array $value): Content
    {
        $block = $value['block'] ?? null;
        $depth = $value['depth'] ?? 0;
        if (!is_bool($block) || !is_int($depth) || $depth < 0) {
            throw new InvalidOutput('a content node with a wrong field');
        }
        $nodes = [];
        foreach (self::list($value, 'nodes', false) as $node) {
            try {
                $nodes[] = TypedTree::fromEncoded(is_array($node) ? $node : []);
            } catch (Throwable $error) {
                throw new InvalidOutput('a content node holds no tree node: ' . $error->getMessage());
            }
        }

        return new Content($nodes, $block, $depth);
    }

    private static function attribute(mixed $pair): Attribute
    {
        if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2 || !is_string($pair[0])) {
            throw new InvalidOutput('an attribute that is no name and value pair');
        }
        if (!is_string($pair[1]) && $pair[1] !== true) {
            throw new InvalidOutput('the attribute ' . $pair[0] . ' has a value that is no string or true');
        }

        return new Attribute($pair[0], $pair[1]);
    }

    /**
     * @param array<mixed> $value
     * @param string $field
     *
     * @throws \MarkupCarve\Carve\Extension\Output\InvalidOutput
     */
    private static function string(array $value, string $field): string
    {
        if (!is_string($value[$field] ?? null)) {
            throw new InvalidOutput('the field ' . $field . ' is no string');
        }

        return $value[$field];
    }

    /**
     * @param array<mixed> $value
     * @param string $field
     * @param bool $optional
     *
     * @throws \MarkupCarve\Carve\Extension\Output\InvalidOutput
     *
     * @return array<mixed>
     */
    private static function list(array $value, string $field, bool $optional = true): array
    {
        $list = $value[$field] ?? ($optional ? [] : null);
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidOutput('the field ' . $field . ' is no list');
        }

        return $list;
    }
}
