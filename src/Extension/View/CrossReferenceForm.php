<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * How `Navigation::headingNumbers()` writes a cross-reference to a numbered heading.
 *
 * @internal
 */
enum CrossReferenceForm: string
{
    case Number = 'number';
    case NumberTitle = 'number-title';
    case Title = 'title';

    /**
     * Any value but `number` and `title` writes the number and the title; only `number-title` reads the titles.
     */
    public static function of(string $value): self
    {
        return self::tryFrom($value) ?? self::NumberTitle;
    }
}
