<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Import\PublishedHeadingIds;
use MarkupCarve\Carve\OptionErrorReason;

/**
 * PHP host import format, kept separate from normative Options.
 *
 */
final readonly class PhpImport
{
    /** @param list<string>|null $preserveHeadingIds */
    public function __construct(
        public ImportFormat $from = ImportFormat::Html,
        public ?int $maxDepth = null,
        public ?array $preserveHeadingIds = null,
        public ?bool $math = null,
        public ?bool $highlight = null,
        public ?bool $fencedDivs = null,
        public ?bool $attributes = null,
        public ?bool $inlineFootnotes = null,
        public ?bool $abbreviations = null,
    ) {
        if ($maxDepth !== null && $maxDepth < 0) {
            throw new CarveOptionError('maxDepth', 'not a count');
        }
        if ($maxDepth !== null && $from !== ImportFormat::Html) {
            throw new CarveOptionError('maxDepth', 'HTML only', OptionErrorReason::UnreadOption);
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
     * @internal Host-only switches passed to the importer boundary.
     *
     * @return array{from: string, maxDepth?: int, preserveHeadingIds?: list<string>, math?: bool,
     *     highlight?: bool, fencedDivs?: bool, attributes?: bool, inlineFootnotes?: bool, abbreviations?: bool}
     */
    public function toArray(): array
    {
        $out = ['from' => $this->from->value];
        foreach (['maxDepth', 'preserveHeadingIds', 'math', 'highlight', 'fencedDivs', 'attributes',
            'inlineFootnotes', 'abbreviations'] as $name) {
            if ($this->{$name} !== null) {
                $out[$name] = $this->{$name};
            }
        }

        return $out;
    }

    /** @internal The default typed GFM request can use the direct table reader. */
    public function usesSimpleGfm(Options $options): bool
    {
        return $this->toArray() === ['from' => 'gfm'] && (new OptionsConverter($options))->isUnselected();
    }

    /** @internal A host companion belongs to the typed options entry path. */
    public function assertTypedOptions(bool $typed): void
    {
        if (!$typed) {
            throw new CarveOptionError('import', 'a PHP companion requires typed Options');
        }
    }
}
