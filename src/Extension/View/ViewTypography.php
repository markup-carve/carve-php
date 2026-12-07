<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Html\Typed\TypedPlainText;

/**
 * The plain text a transform reads under the typography of its render (C2-H-143): `plain()` gives smart punctuation
 * its glyph with the render's quotes, `written()` its source when smart typography is off.
 *
 * @internal
 */
final readonly class ViewTypography
{
    /**
     * @param bool $smart
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    public function __construct(private bool $smart = true, private ?array $quotes = null)
    {
    }

    public function plain(): TypedPlainText
    {
        return new TypedPlainText(false, $this->smart ? $this->quotes : null);
    }

    public function written(): TypedPlainText
    {
        return new TypedPlainText(!$this->smart, $this->smart ? $this->quotes : null);
    }
}
