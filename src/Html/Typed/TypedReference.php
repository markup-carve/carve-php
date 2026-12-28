<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;

/**
 * What a link or image reference use resolved to (C2-I-081 to C2-I-084): its definition's destination and tooltip,
 * or the id of the heading a link's text names.
 *
 * @internal
 */
final readonly class TypedReference
{
    /**
     * The namespace of link and image reference uses.
     *
     * @var string
     */
    public const NAMESPACE = 'link';

    /**
     * @param string|null $destination
     * @param string|null $tooltip
     * @param \MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition|null $definition Null for the id of a heading.
     */
    public function __construct(
        public ?string $destination,
        public ?string $tooltip = null,
        public ?LinkReferenceDefinition $definition = null,
    ) {
    }
}
