<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The standard renderer of a catalog row as an option array names it, with the row's one renderer option
 * (`rendererOptions` of `data/extensions.json`, C2-T-010) already checked against the catalog.
 *
 * @internal Hosts pass `Option\StandardRenderer` or a configured bundle.
 */
final readonly class StandardChoice
{
    public function __construct(public ?string $mode = null, public ?string $locale = null)
    {
    }

    /**
     * The definitions of the row with this option, as the typed API spells it: the configured bundle. Null when the
     * row takes no option or refuses the value.
     *
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>|null
     */
    public function definitions(string $name): ?array
    {
        $tabs = TabsMode::tryFrom($this->mode ?? '');
        $cite = CitationMode::tryFrom($this->mode ?? '');

        return match (true) {
            $name === ClaimName::TABS && $tabs !== null => Tabs::bundle($tabs)->definitions(),
            $name === ClaimName::CODE_GROUP && $tabs !== null => CodeGroup::bundle($tabs)->definitions(),
            $name === ClaimName::CITE && $cite !== null => Citations::standardDefinitions($cite),
            $name === ClaimName::SMART_QUOTES && $this->locale !== null => SmartQuotes::bundle($this->locale)->definitions(),
            default => null,
        };
    }
}
