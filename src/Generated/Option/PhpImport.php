<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use MarkupCarve\Carve\Import\PublishedHeadingIds;
use MarkupCarve\Carve\OptionError;

/**
 * PHP host import format, kept separate from normative Options.
 *
 * @internal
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
            throw new OptionError('option maxDepth: not a count');
        }
        if ($maxDepth !== null && $from !== ImportFormat::Html) {
            throw new OptionError('option maxDepth: HTML only');
        }
        if ($preserveHeadingIds !== null) {
            PublishedHeadingIds::read($preserveHeadingIds);
            if ($from === ImportFormat::Html) {
                throw new OptionError('option preserveHeadingIds: Markdown, GFM or Djot only');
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
                throw new OptionError('option ' . $name . ': Markdown or GFM only');
            }
        }
    }
}
