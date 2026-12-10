<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

/**
 * One entry a citation key resolves to (C2-X-058): the blocks of its description, or of a CSL-JSON item, and the
 * author and year the author-date mode labels it with.
 *
 * @internal
 */
final readonly class CitationEntry
{
    /**
     * @var string
     */
    public const AUTHOR_DATE = 'author-date';

    /**
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     * @param string|null $author
     * @param string|null $year
     */
    public function __construct(public array $blocks, public ?string $author = null, public ?string $year = null)
    {
    }

    /**
     * The fixed template of 0.1: `Family, Given (Year). Title.`, with missing parts and their separators left out.
     *
     * @param array<mixed> $csl
     */
    public static function fromCsl(array $csl): self
    {
        $authors = is_array($csl['author'] ?? null) && array_is_list($csl['author']) ? $csl['author'] : [];
        $year = self::cslYear($csl['issued'] ?? null);
        $text = self::cslText($authors, $year, is_string($csl['title'] ?? null) ? $csl['title'] : '');
        $first = $authors[0] ?? null;
        $author = is_array($first) ? ($first['literal'] ?? $first['family'] ?? null) : null;

        return new self(
            $text === '' ? [] : [new Paragraph([new Text($text)])],
            is_string($author) ? $author : null,
            $year === '' ? null : $year,
        );
    }

    /**
     * The label of a use: the number, or under author-date the author and year (the year alone with
     * `mode="suppress-author"`).
     */
    public function label(int $number, string $mode, bool $suppress): string
    {
        if ($mode !== self::AUTHOR_DATE) {
            return (string)$number;
        }
        if ($suppress) {
            return $this->year ?? (string)$number;
        }
        $label = trim(($this->author ?? '') . ' ' . ($this->year ?? ''));

        return $label === '' ? (string)$number : $label;
    }

    /**
     * @param array<mixed> $authors
     * @param string $year
     * @param string $title
     */
    private static function cslText(array $authors, string $year, string $title): string
    {
        $head = implode('; ', array_filter(array_map(self::formatName(...), $authors), static fn (string $n): bool => $n !== ''));
        if ($year !== '') {
            $head = $head === '' ? '(' . $year . ')' : $head . ' (' . $year . ')';
        }
        $parts = array_values(array_filter([$head, $title], static fn (string $p): bool => $p !== ''));

        return $parts === [] ? '' : implode('. ', $parts) . '.';
    }

    private static function formatName(mixed $name): string
    {
        if (!is_array($name)) {
            return '';
        }
        $literal = $name['literal'] ?? null;
        $family = $name['family'] ?? null;
        $given = $name['given'] ?? null;
        if (is_string($literal) && $literal !== '') {
            return $literal;
        }
        if (is_string($family) && is_string($given) && $given !== '') {
            return $family . ', ' . $given;
        }

        return is_string($family) ? $family : '';
    }

    private static function cslYear(mixed $issued): string
    {
        if (!is_array($issued)) {
            return '';
        }
        $parts = $issued['date-parts'] ?? null;
        $year = is_array($parts) && is_array($parts[0] ?? null) ? ($parts[0][0] ?? null) : null;
        if (is_int($year) || is_float($year)) {
            return (string)$year;
        }

        return is_string($issued['literal'] ?? null) ? $issued['literal'] : '';
    }
}
