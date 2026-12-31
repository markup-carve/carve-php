<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\OutputWriter;
use WeakMap;
use function strtolower;

/**
 * C2-X-085: the attributes that a renderer gets blanked because their destination is denied. A renderer never sees the
 * denied value, so the output writer reads here what it has to report.
 *
 * @internal
 */
final class BlankedDestinations
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Extension\Output\Attribute, true>
     */
    private WeakMap $blanked;

    public function __construct(private readonly Options $o)
    {
        $this->blanked = new WeakMap();
    }

    /**
     * @param array<array{0: string, 1: string|null}> $pairs The filtered pairs of `AttrWriter::pairs()`.
     * @param \MarkupCarve\Carve\Attrs|null $authored
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    public function attributes(array $pairs, ?Attrs $authored): array
    {
        $attributes = [];
        foreach ($pairs as [$name, $value]) {
            $attribute = new Attribute($name, $value ?? true);
            if ($value === '' && isset(OutputWriter::URL_SINKS[strtolower($name)]) && $this->denied($name, $authored)) {
                $this->blanked[$attribute] = true;
            }
            $attributes[] = $attribute;
        }

        return $attributes;
    }

    public function has(Attribute $attribute): bool
    {
        return isset($this->blanked[$attribute]);
    }

    private function denied(string $name, ?Attrs $authored): bool
    {
        foreach ($authored->pairs ?? [] as [$key, $value]) {
            if ($key === $name) {
                return !UrlPolicy::passes($value, $this->o);
            }
        }

        return false;
    }
}
