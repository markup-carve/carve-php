<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Json\TypedTree;
use UnexpectedValueException;

/**
 * Adapt the conformance corpus's host registrations to the PHP callback API.
 */
final class ClauseHost
{
    /**
     * @param array<string, mixed> $case
     *
     * @return array<\MarkupCarve\Carve\Extension\DocumentTransform>
     */
    public static function documentTransforms(array $case): array
    {
        $transforms = [];
        foreach ($case['host']['documentTransforms'] ?? [] as $registration) {
            $transforms[] = new DocumentTransform(
                $registration['name'],
                static fn (Document $view): Document => self::edit($view, $registration),
            );
        }

        return $transforms;
    }

    /**
     * Edits the view by path copies, so every node the registration does not touch stays the same object.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $view
     * @param array<string, mixed> $registration
     */
    private static function edit(Document $view, array $registration): Document
    {
        $steps = array_map(intval(...), array_column(array_chunk(array_slice(explode('/', $registration['after']), 1), 2), 1));
        $last = array_pop($steps);
        if (isset($registration['setValue'])) {
            $steps[] = $last;

            return self::at($view, $steps, static fn (object $node): object => method_exists($node, 'withValue')
                ? $node->withValue($registration['setValue'])
                : throw new UnexpectedValueException('the node has no value'));
        }
        if (isset($registration['setLevel'])) {
            $steps[] = $last;

            return self::at($view, $steps, static fn (object $node): object => $node instanceof Heading
                ? $node->withLevel($registration['setLevel'])
                : throw new UnexpectedValueException('not a heading'));
        }
        $insert = $registration['insert'];
        unset($insert['slots']);
        $node = TypedTree::fromEncoded($insert);

        return self::at($view, $steps, static function (object $parent) use ($last, $node): object {
            $children = self::childrenOf($parent);
            array_splice($children, $last + 1, 0, [$node]);

            return self::withChildren($parent, $children);
        });
    }

    /**
     * @param object $node
     * @param array<int> $steps Child indexes from `$node` down to the node `$edit` changes.
     * @param \Closure(object): object $edit
     *
     * @throws \UnexpectedValueException
     *
     * @return ($node is \MarkupCarve\Carve\Ast\Generated\Document ? \MarkupCarve\Carve\Ast\Generated\Document : object)
     */
    private static function at(object $node, array $steps, Closure $edit): object
    {
        if ($steps === []) {
            return $edit($node);
        }
        $at = array_shift($steps);
        $children = self::childrenOf($node);
        $children[$at] = self::at($children[$at] ?? throw new UnexpectedValueException('no such child'), $steps, $edit);

        return self::withChildren($node, $children);
    }

    /**
     * @throws \UnexpectedValueException
     *
     * @return array<object>
     */
    private static function childrenOf(object $node): array
    {
        return property_exists($node, 'children') && is_array($node->children)
            ? $node->children
            : throw new UnexpectedValueException('the node has no children');
    }

    /**
     * @param object $node
     * @param array<object> $children
     *
     * @throws \UnexpectedValueException
     */
    private static function withChildren(object $node, array $children): object
    {
        return method_exists($node, 'withChildren')
            ? $node->withChildren($children)
            : throw new UnexpectedValueException('the node has no children');
    }
}
