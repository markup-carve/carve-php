<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Generated\Tables;

/**
 * C2-W-039, C2-W-120: the name a plain div has by its classes.
 *
 * @internal
 */
final class DivNames
{
    /**
     * @var array<string, true>|null
     */
    private ?array $claimed = null;

    /**
     * @param array<object|string> $extensions The registrations of the caller, as definitions or standard names.
     */
    public function __construct(private readonly array $extensions)
    {
    }

    /**
     * The first class, where it can be a name with no other meaning.
     *
     * @param array<string> $classes
     */
    public function of(array $classes): ?string
    {
        $first = $classes[0] ?? null;
        if ($first === null || !BraceBlock::isName($first) || isset(Tables::DIV_NAME_KINDS[$first])) {
            return null;
        }

        return $this->isClaimed($first) ? null : $first;
    }

    /**
     * Whether a registered matcher claims a div with this name (C2-X-008).
     */
    public function isClaimed(string $name): bool
    {
        return isset(($this->claimed ??= $this->claimedNames())[$name]);
    }

    /**
     * C2-W-081: whether the classes of a div let the hard-break opener stand for the last of them by default. The
     * opener has no place for a name, so a div that has one is written in the class form.
     *
     * @param array<string> $classes
     */
    public function leaveOpener(array $classes): bool
    {
        return count($classes) === 1 || $this->of($classes) === null;
    }

    /**
     * @return array<string, true>
     */
    private function claimedNames(): array
    {
        $names = [];
        foreach ($this->extensions as $extension) {
            $definitions = is_string($extension) ? Standard::definitions($extension) ?? [] : [$extension];
            foreach ($definitions as $definition) {
                $matcher = $definition instanceof ExtensionDefinition ? $definition->matcher : null;
                if ($matcher?->form === BlockExtensionForm::Div) {
                    $names[$matcher->name] = true;
                }
            }
        }

        return $names;
    }
}
