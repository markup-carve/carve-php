<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Selects conservative source readers before the full parser.
 *
 * @internal
 */
final class SmallSource
{
    public function render(string $source, bool $strict = false): ?string
    {
        if (str_starts_with($source, ':')) {
            $colons = $this->colonLine($source, $strict);
            if ($colons !== null) {
                return $colons;
            }
        }
        if ((str_starts_with($source, '[') || str_starts_with($source, '*[')) && str_contains($source, ']: ')) {
            return (new SimpleReferences())->render($source, $strict);
        }

        return strpbrk($source, '*~|!()=') === false ? (new SimpleParagraph())->render($source) : null;
    }

    private function colonLine(string $source, bool $strict): ?string
    {
        $line = rtrim($source, " \n");
        $length = strlen($line);
        if ($length === 0 || strspn($line, ':') !== $length) {
            return null;
        }
        if ($length < 3) {
            return '<p>' . $line . '</p>';
        }

        return $strict ? null : "<div>\n\n</div>";
    }
}
