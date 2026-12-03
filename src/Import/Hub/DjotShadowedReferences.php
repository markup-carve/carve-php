<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Writer\ReferenceHrefLosses;

/**
 * carve#7231 (carve-js `import/src/djot-unresolved.ts`): a link Djot leaves unresolved is written as a Carve reference
 * with no definition, which C2-I-084 resolves to a heading of the same text. Such a link keeps its brackets as text.
 *
 * @internal
 */
final class DjotShadowedReferences
{
    /**
     * @var array<string, true>|null
     */
    private ?array $headings = null;

    /**
     * @param array<string> $headingLabels The label of each heading's implicit Djot reference.
     * @param string|null $sentinel The character `DjotHtml` stands in for an authored U+FFFD.
     */
    public function __construct(
        private readonly array $headingLabels,
        private readonly ?string $sentinel,
    ) {
    }

    public function shadows(string $key): bool
    {
        // Djot resolves a plain ASCII key against the same heading text Carve would read, so only Djot misses it.
        if ($this->headingLabels === [] || ($this->sentinel === null && preg_match('/\A[A-Za-z0-9 ]*\z/', $key) === 1)) {
            return false;
        }
        if ($this->headings === null) {
            $this->headings = [];
            foreach ($this->headingLabels as $label) {
                $this->headings[Resolver::nfc(Chars::fold($this->native($label)))] = true;
            }
        }
        $key = $this->native($key);
        // A key of letters, digits and spaces holds no inline markup, so its heading text is the folded key.
        $text = preg_match('/\A[\p{L}\p{N} \x{FFFD}]*\z/u', $key) === 1
            ? Resolver::nfc(Chars::fold($key))
            : ReferenceHrefLosses::headingKey($key);

        return isset($this->headings[$text]);
    }

    /**
     * The reference brackets and attributes after the label, as Djot wrote them.
     */
    public static function suffix(Link|Image $node, ?string $label = null): string
    {
        $suffix = '][' . ($label ?? $node->getReferenceLabel()) . ']';
        $attributes = $node->getAttributes();
        if ($attributes === []) {
            return $suffix;
        }
        $parts = [];
        foreach ($attributes as $key => $value) {
            $parts[] = match (true) {
                $key === 'id' => '#' . $value,
                $key === 'class' => '.' . implode(' .', preg_split('/\s+/', trim($value)) ?: []),
                default => $key . '="' . addcslashes($value, '"\\') . '"',
            };
        }

        return $suffix . '{' . implode(' ', $parts) . '}';
    }

    private function native(string $text): string
    {
        return $this->sentinel === null ? $text : str_replace($this->sentinel, "\u{FFFD}", $text);
    }
}
