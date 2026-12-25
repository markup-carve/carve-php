<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Reads the page break declarations of a `style` (C2-M-122).
 *
 * @internal
 */
final class PageBreakStyles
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
     * Null when the element gives no page break.
     */
    public function of(HtmlNode $node): ?PageBreakStyle
    {
        $style = $node->attr('style');
        if ($style === null || (stripos($style, 'break-') === false && !str_contains($style, '/*'))) {
            return null;
        }
        $texts = [];
        $sides = [];
        $applying = [];
        foreach ((new CssParts($style))->all as $at => $part) {
            $text = trim($part->text, self::WS);
            if ($text === '') {
                continue;
            }
            $texts[$at] = $text;
            $declaration = $this->declaration($part->bare);
            if ($declaration === null) {
                continue;
            }
            [$side, $breaks, $important] = $declaration;
            $sides[$at] = $side;
            if ($important || !($applying[$side]['important'] ?? false)) {
                $applying[$side] = ['important' => $important, 'breaks' => $breaks];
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

        return new PageBreakStyle($before, $after, implode('; ', $kept));
    }

    /**
     * @return array{0: string, 1: bool, 2: bool}|null The side, whether the value breaks there and whether it is important.
     */
    private function declaration(string $bare): ?array
    {
        $colon = strpos($bare, ':');
        $property = $colon === false ? null : self::PROPERTIES[strtolower(trim(substr($bare, 0, $colon), self::WS))] ?? null;
        if ($property === null) {
            return null;
        }
        [$value, $important] = $this->value(substr($bare, $colon + 1));

        return [$property[0], $value === $property[1], $important];
    }

    /**
     * @return array{0: string, 1: bool} The value in lower case without its important mark, and whether it had one.
     */
    private function value(string $written): array
    {
        $value = strtolower(trim($written, self::WS));
        if (!str_ends_with($value, 'important')) {
            return [$value, false];
        }
        $mark = rtrim(substr($value, 0, -strlen('important')), self::WS);

        return str_ends_with($mark, '!') ? [rtrim(substr($mark, 0, -1), self::WS), true] : [$value, false];
    }
}
