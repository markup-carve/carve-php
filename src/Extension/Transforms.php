<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\View\DefaultAttributes;
use MarkupCarve\Carve\Extension\View\InlineFootnotesToParentheses;
use MarkupCarve\Carve\Extension\View\TabNormalize;

/**
 * The standard document transforms (C2-X-053): each returns a bundle with one transform and no
 * definitions; pass `$bundle->transforms()` to `Engine::renderWithDocumentTransforms()`.
 */
final class Transforms
{
    /**
     * Default attributes per node type, merged under the authored ones: `class` adds classes, `id` sets a missing id,
     * any other key a missing pair.
     *
     * @param array<string, array<string, string>> $defaults Node type to its default attributes.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function defaultAttributes(array $defaults): Bundle
    {
        return new Bundle([], [new DocumentTransform('carve.defaultAttributes', new DefaultAttributes($defaults))]);
    }

    /**
     * Replaces each tab in code blocks and code spans with `$width` spaces.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public static function tabNormalize(int $width = 2): Bundle
    {
        if ($width < 0 || $width > 16) {
            throw new CarveOptionError('tab_normalize', 'tab width must be an integer from 0 to 16', below: '/width');
        }

        return new Bundle([], [new DocumentTransform('carve.tabNormalize', new TabNormalize(str_repeat(' ', $width)))]);
    }

    /**
     * Writes each inline footnote as its content in parentheses after a space, for targets without notes.
     */
    public static function inlineFootnotesToParentheses(): Bundle
    {
        return new Bundle([], [new DocumentTransform('carve.inlineFootnotesToParentheses', new InlineFootnotesToParentheses())]);
    }
}
