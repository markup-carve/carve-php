<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Import\PublishedHeadingIds;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;

/**
 * PHP host import format, kept separate from normative Options.
 */
final readonly class PhpImport
{
    /**
     * Validate the import switches.
     *
     * @param \MarkupCarve\Carve\Option\ImportFormat $from
     * @param list<string>|null $preserveHeadingIds
     * @param bool|null $math
     * @param bool|null $highlight
     * @param bool|null $fencedDivs
     * @param bool|null $attributes
     * @param bool|null $inlineFootnotes
     * @param bool|null $abbreviations
     * @param array<string, string>|null $alignmentClasses HTML text-align value to one Carve class.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function __construct(
        public ImportFormat $from = ImportFormat::Html,
        public ?array $preserveHeadingIds = null,
        public ?bool $math = null,
        public ?bool $highlight = null,
        public ?bool $fencedDivs = null,
        public ?bool $attributes = null,
        public ?bool $inlineFootnotes = null,
        public ?bool $abbreviations = null,
        public ?array $alignmentClasses = null,
    ) {
        if ($alignmentClasses !== null) {
            if ($from !== ImportFormat::Html) {
                throw new CarveOptionError('alignmentClasses', 'HTML only', OptionErrorReason::UnreadOption);
            }
            foreach ($alignmentClasses as $alignment => $class) {
                if (
                    !is_string($alignment) || !in_array(strtolower($alignment), ['left', 'center', 'right'], true)
                    || !is_string($class) || preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/D', $class) !== 1
                ) {
                    throw new CarveOptionError('alignmentClasses', 'expected left, center or right mapped to one class name');
                }
            }
        }
        if ($preserveHeadingIds !== null) {
            PublishedHeadingIds::read($preserveHeadingIds);
            if ($from === ImportFormat::Html || $from === ImportFormat::Bbcode) {
                throw new CarveOptionError('preserveHeadingIds', 'Markdown, GFM or Djot only', OptionErrorReason::UnreadOption);
            }
        }
        if ($from !== ImportFormat::Markdown && $from !== ImportFormat::Gfm) {
            $this->checkHubFlags();
        }
    }

    private function checkHubFlags(): void
    {
        foreach (['math', 'highlight', 'fencedDivs', 'attributes', 'inlineFootnotes', 'abbreviations'] as $name) {
            if ($this->{$name} !== null) {
                throw new CarveOptionError($name, 'Markdown or GFM only', OptionErrorReason::UnreadOption);
            }
        }
    }

    /**
     * The default typed GFM request can use the direct table reader.
     *
     * @internal
     */
    public function usesSimpleGfm(Options $options): bool
    {
        return (new OptionArrays())->phpImport($this) === ['from' => 'gfm'] && (new OptionsConverter($options))->isUnselected();
    }

    /**
     * A host companion belongs to the typed options entry path.
     *
     * @internal
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function assertTypedOptions(bool $typed): void
    {
        if (!$typed) {
            throw new CarveOptionError('import', 'a PHP companion requires typed Options');
        }
    }
}
