<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * C2-M-122: the page breaks the `style` of an element gives, and the declarations it leaves.
 *
 * @internal
 */
final class PageBreakStyle
{
    /**
     * @var string
     */
    private const WS = " \t\n\f\r";

    /**
     * The side of each property and the value that forces a page break there.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const PROPERTIES = [
        'page-break-before' => ['before', 'always'],
        'break-before' => ['before', 'page'],
        'page-break-after' => ['after', 'always'],
        'break-after' => ['after', 'page'],
    ];

    /**
     * @param bool $before
     * @param bool $after
     * @param string $rest The value left for the `style`; empty when no declaration is left.
     */
    private function __construct(
        public readonly bool $before,
        public readonly bool $after,
        private readonly string $rest,
    ) {
    }

    /**
     * Null when the element gives no page break.
     */
    public static function of(HtmlNode $node): ?self
    {
        $style = $node->attr('style');
        if ($style === null || (stripos($style, 'break-') === false && !str_contains($style, '/*'))) {
            return null;
        }
        $texts = [];
        $sides = [];
        $applying = [];
        foreach (CssParts::splitWithComments($style) as $at => [$text, $bare]) {
            $text = trim($text, self::WS);
            if ($text === '') {
                continue;
            }
            $texts[$at] = $text;
            [$name, $value] = explode(':', $bare, 2) + [1 => ''];
            $property = self::PROPERTIES[strtolower(trim($name, self::WS))] ?? null;
            if ($property === null) {
                continue;
            }
            [$side, $breaking] = $property;
            [$value, $important] = self::value($value);
            $sides[$at] = $side;
            if ($important || !($applying[$side]['important'] ?? false)) {
                $applying[$side] = ['important' => $important, 'breaks' => $value === $breaking];
            }
        }
        $before = $applying['before']['breaks'] ?? false;
        $after = $applying['after']['breaks'] ?? false;
        if (!$before && !$after) {
            return null;
        }
        $kept = array_filter(
            $texts,
            static fn (int $at): bool => match ($sides[$at] ?? '') {
                'before' => !$before,
                'after' => !$after,
                default => true,
            },
            ARRAY_FILTER_USE_KEY,
        );

        return new self($before, $after, implode('; ', $kept));
    }

    /**
     * Takes the declarations of the sides that give a break out of the `style`.
     */
    public function takeOut(HtmlNode $node): void
    {
        if ($this->rest === '') {
            unset($node->attrs['style']);
        } else {
            $node->attrs['style'] = $this->rest;
        }
    }

    /**
     * @return array{0: string, 1: bool} The value in lower case without its important mark, and whether it had one.
     */
    private static function value(string $written): array
    {
        $value = strtolower(trim($written, self::WS));
        if (!str_ends_with($value, 'important')) {
            return [$value, false];
        }
        $mark = rtrim(substr($value, 0, -strlen('important')), self::WS);

        return str_ends_with($mark, '!') ? [rtrim(substr($mark, 0, -1), self::WS), true] : [$value, false];
    }
}
