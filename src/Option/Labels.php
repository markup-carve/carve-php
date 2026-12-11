<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

use MarkupCarve\Carve\CarveOptionError;
use function is_string;

/**
 * The generated accessible names and texts (C2-H-125). A null core label keeps the default of `options.json`; an
 * extension reads its own labels from `$extensions` under its qualified name, as `carve.details` or
 * `carve.spoilerBlock`.
 */
final readonly class Labels
{
    /**
     * @var string
     */
    private const QUALIFIED = '/^[A-Za-z][A-Za-z0-9_-]*(?:\\.[A-Za-z][A-Za-z0-9_-]*)+$/D';

    /**
     * @param string|null $footnoteBacklink
     * @param string|null $indexBackref
     * @param string|null $tabsGroup
     * @param string|null $codeGroup
     * @param string|null $endnotes
     * @param string|null $tocNav
     * @param string|null $task
     * @param string|null $admonitionNote
     * @param string|null $admonitionTip
     * @param string|null $admonitionWarning
     * @param string|null $admonitionDanger
     * @param string|null $admonitionInfo
     * @param string|null $admonitionSuccess
     * @param string|null $admonitionExample
     * @param string|null $admonitionQuote
     * @param array<string, string> $extensions Extension labels; each key holds a dot (`namespace.name`).
     */
    public function __construct(
        public ?string $footnoteBacklink = null,
        public ?string $indexBackref = null,
        public ?string $tabsGroup = null,
        public ?string $codeGroup = null,
        public ?string $endnotes = null,
        public ?string $tocNav = null,
        public ?string $task = null,
        public ?string $admonitionNote = null,
        public ?string $admonitionTip = null,
        public ?string $admonitionWarning = null,
        public ?string $admonitionDanger = null,
        public ?string $admonitionInfo = null,
        public ?string $admonitionSuccess = null,
        public ?string $admonitionExample = null,
        public ?string $admonitionQuote = null,
        public array $extensions = [],
    ) {
        $this->check($extensions);
    }

    /**
     * The map type is not checked at run time; a core or misspelled key would otherwise be ignored.
     *
     * @param array<array-key, object|scalar|null> $extensions
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function check(array $extensions): void
    {
        foreach ($extensions as $key => $value) {
            $below = '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
            if (!is_string($key) || preg_match(self::QUALIFIED, $key) !== 1) {
                throw new CarveOptionError('labels', 'unknown label ' . $key, below: $below);
            }
            if (!is_string($value)) {
                throw new CarveOptionError('labels', 'not a map of strings', below: $below);
            }
        }
    }
}
