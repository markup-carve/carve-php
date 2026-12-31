<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Inline\Chars;

/**
 * Keeps the first heading and id for each normalized reference key.
 *
 * @internal
 */
final class ReferenceTargets
{
    /**
     * @var array<string, string>
     */
    private array $headings = [];

    /**
     * @var array<string, string>
     */
    private array $ids = [];

    /**
     * @var array<string, string>
     */
    private array $plainKeys = [];

    public function heading(string $plain, string $id): void
    {
        $key = Resolver::nfc(Chars::fold($plain));
        if ($key !== '') {
            $this->headings[$key] ??= $id;
        }
        $this->id($id);
    }

    public function id(string $id): void
    {
        $this->ids[Resolver::nfc($id)] ??= $id;
    }

    /**
     * @param array<string, string> $ids
     */
    public function addIds(array $ids): void
    {
        $this->ids += $ids;
    }

    public function hasHeadings(): bool
    {
        return $this->headings !== [];
    }

    public function cachedPlain(string $key): ?string
    {
        return $this->plainKeys[$key] ?? null;
    }

    public function rememberPlain(string $key, string $plain): string
    {
        return $this->plainKeys[$key] = Resolver::nfc(Chars::fold($plain));
    }

    /**
     * The folded plain text of each key read so far.
     *
     * @return array<string, string>
     */
    public function plainKeys(): array
    {
        return $this->plainKeys;
    }

    public function headingHref(string $plain): ?string
    {
        $id = $this->headings[$plain] ?? null;

        return $id === null ? null : '#' . $id;
    }

    public function xrefHref(string $key): ?string
    {
        $id = $this->ids[Resolver::nfc($key)] ?? null;

        return $id === null ? null : '#' . $id;
    }
}
