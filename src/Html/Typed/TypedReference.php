<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Link;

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

    public function __construct(public ?string $destination, public ?string $tooltip = null)
    {
    }

    /**
     * A use the resolve stage resolves: a keyed link or image in the link namespace.
     */
    public static function isUse(Link|Image $node): bool
    {
        return $node->key !== null && $node->namespace === self::NAMESPACE;
    }
}
