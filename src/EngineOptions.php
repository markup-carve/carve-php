<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use Closure;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Extension\StandardChoice;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\DiffFragmentTargets;
use MarkupCarve\Carve\Html\OpaqueHtml;
use MarkupCarve\Carve\Option\Adapter;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\SoftBreak;
use function in_array;
use function is_bool;

/**
 * Validated options of options.json (C2-H-137). Every option of the table is accepted, also the ones
 * that only the formatter or the linter read; an unknown name or a bad value throws CarveOptionError.
 *
 * @internal
 */
final class EngineOptions
{
    use OptionsSetters;

    public ?EngineReplay $replay = null;

    /**
     * @var array<string, array{type: string}>
     */
    private const FORWARD_OPTIONS = [
        'xrefDisplay' => ['type' => 'boolean', 'readBy' => ['render']],
        'idPrefix' => ['type' => 'string', 'readBy' => ['render']],
    ];

    public HeadingIds $headingIds = HeadingIds::KeepCase;

    /**
     * Keep the heading ids a resolved tree holds instead of generating them under `headingIds`, as an export does.
     */
    public bool $parseIds = false;

    /**
     * With `parseIds`, the value under which a heading without an id gets one; null leaves it without.
     */
    public ?HeadingIds $missingIds = null;

    public RenderMode $mode = RenderMode::Interactive;

    public RenderProfile $profile = RenderProfile::Full;

    public bool $rawHtml = false;

    public bool $xhtml = false;

    public bool $stripAuthoredStyle = false;

    /**
     * C2-M-102: the editor that wrote the imported HTML.
     */
    public Adapter $adapter = Adapter::Generic;

    /**
     * C2-M-112: a table with a cell of blocks is imported as a list table.
     */
    public bool $listTable = false;

    /**
     * @var array<\MarkupCarve\Carve\Extension\ExtensionDefinition> C2-X-002, C2-X-033.
     */
    public array $extensions = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\NodeRenderer> The registered renderers by name and version
     *   (C2-X-033).
     */
    public array $rendered = [];

    /**
     * A registered renderer is host code the caller passed, not the standard renderer of its extension.
     */
    public bool $hostRendered = false;

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\NodeRenderer|\MarkupCarve\Carve\Extension\StandardChoice>
     */
    private array $rendererOptions = [];

    public bool $roundtrip = false;

    public bool $xrefDisplay = false;

    public string $idPrefix = '';

    /**
     * C2-H-075: the semantic span keys from inside out, with what a registered extension sets.
     *
     * @var array<array{0: string, 1: string|null}>
     */
    public array $semanticKeys = self::SEMANTIC_KEYS;

    /**
     * The quote glyphs of a registered extension and its apostrophe, or null for those of C2-H-078.
     *
     * @var array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    public ?array $quotes = null;

    /**
     * @var array<array{0: string, 1: string|null}>
     */
    public const SEMANTIC_KEYS = [['abbr', 'title'], ['time', 'datetime'], ['kbd', null]];

    /**
     * The one renderer option of a catalog row, its values, and whether it is open to any string (`rendererOptions` of
     * `data/extensions.json`); an open locale falls back to its language, then to `en` (C2-X-075).
     *
     * @var array<string, array{0: string, 1: array<string>, 2?: true}>
     */
    private const RENDERER_OPTIONS = [
        'carve.tabs' => ['mode', ['css', 'aria']],
        'carve.codeGroup' => ['mode', ['css', 'aria']],
        'carve.cite' => ['mode', ['numbered', 'author-date']],
        'carve.smartQuotes' => [
            'locale', [
                'en', 'de', 'de-CH', 'fr', 'pl', 'ru', 'ja', 'zh', 'sv', 'da',
                'fi', 'cs', 'hu', 'it', 'es', 'pt', 'nl', 'nb', 'nn', 'uk',
            ],
            true,
        ],
    ];

    public bool $sections = true;

    public bool $smartTypography = true;

    public bool $sourceLines = false;

    public bool $strictLosses = false;

    /**
     * @var array<string, string>
     */
    public array $labels = [];

    /**
     * @var array<string, string>
     */
    public array $symbols = [];

    /**
     * Deny list or allow list of lowercased schemes (C2-H-128).
     *
     * @var array<string, true>
     */
    public array $schemes = [];

    public bool $allowList = false;

    public ?string $mentionUrl = null;

    public ?string $tagUrl = null;

    public ?Closure $resolveMention = null;

    public ?Closure $resolveTag = null;

    public mixed $socialContext = null;

    public bool $socialHasContext = false;

    public ?Closure $includeResolver = null;

    public ?string $includeFile = null;

    public int $includeDepth = Tables::INCLUDE_DEPTH;

    public int $includeBytes = Tables::INCLUDE_BYTES;

    public int $includeCount = Tables::INCLUDE_COUNT;

    public int $includeDiagnostics = Tables::INCLUDE_DIAGNOSTICS;

    public SoftBreak $softBreak = SoftBreak::Newline;

    /**
     * C2-H-204: the allowed render-loss codes.
     *
     * @var array<string, true>
     */
    public array $allowLosses = [];

    public int $maxLosses = 100;

    /**
     * C2-H-208: the levels every heading of the render view moves down.
     */
    public int $headingShift = 0;

    /**
     * C2-H-206: host HTML for a code block, or null to keep the default.
     *
     * @var \Closure(\MarkupCarve\Carve\Node, string, \MarkupCarve\Carve\Json\TypedNodeMap): mixed|null
     */
    public ?Closure $codeBlockRenderer = null;

    /**
     * The `codeBlockRenderer` as given; the readonly renderer calls it directly.
     */
    public ?Closure $typedCodeBlockRenderer = null;

    /**
     * Set while a diff renders one fragment of a view: the view's reference targets (C2-H-219).
     */
    public ?DiffFragmentTargets $fragmentTargets = null;

    /**
     * Set while a diff renders: how it writes raw HTML until its lines are in place.
     */
    public ?OpaqueHtml $opaque = null;

    /**
     * @param array<string, mixed> $options
     * @param array<string>|null $stages
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return self
     */
    public static function from(array $options, ?array $stages = null): self
    {
        $o = new self();
        foreach (Tables::OPTIONS['labels']['default'] as $k => $v) {
            $o->labels[$k] = $v;
        }
        $o->setUrlPolicy([]);
        foreach ($options as $name => $value) {
            try {
                $reads = in_array($name, ['xhtml', 'stripAuthoredStyle'], true)
                    ? ['render'] : self::optionReads((string)$name);
                if ($stages !== null && $reads !== null && array_intersect((array)$reads, $stages) === []) {
                    throw new CarveOptionError($name, 'not read by this call', OptionErrorReason::UnreadOption);
                }
                self::assign($o, (string)$name, $value);
            } catch (CarveOptionError $error) {
                if ($error->option === (string)$name) {
                    throw $error;
                }

                throw new CarveOptionError((string)$name, $error->getMessage(), $error->reason, previous: $error);
            }
        }
        // Choose the channel after all options are read, independent of map order.
        foreach ($o->extensions as $extension) {
            $o->channel($extension);
        }

        return $o;
    }

    private function channel(ExtensionDefinition $extension): void
    {
        $row = $this->rendererOptions === [] ? null : Standard::row($extension->name);
        $renderer = $this->rendererOptions[$extension->name] ?? ($row === null ? null : $this->rendererOptions[$row] ?? null);
        $this->hostRendered = $this->hostRendered || $renderer !== null && !$renderer instanceof StandardChoice;
        if ($renderer instanceof StandardChoice) {
            if ($extension->quotes !== null && ($renderer->mode !== null || $renderer->locale !== null)) {
                $bundle = $renderer->locale === null ? SmartQuotes::bundle() : SmartQuotes::bundle($renderer->locale);
                $this->quotes = self::quotesOf($bundle->definitions()[0]);

                return;
            }
            $renderer = $renderer->mode === null
                ? Standard::renderer($extension->name, $this->mode)
                : Standard::renderer($extension->name, $this->mode, $renderer->mode);
        }
        if ($renderer === null) {
            $renderer = $this->mode === RenderMode::Static ? $extension->buildTimeRenderer : $extension->renderer;
            // The renderer of an extension the host defined is host code as well.
            $this->hostRendered = $this->hostRendered
                || $renderer !== null && Standard::definitions($extension->name) === null && Standard::row($extension->name) === null;
        }
        if ($renderer !== null) {
            $this->rendered[$extension->name . "\0" . $extension->version] = $renderer;
        }
    }

    private static function assign(self $o, string $name, mixed $value): void
    {
        if ($name === 'xhtml' || $name === 'stripAuthoredStyle') {
            if (!is_bool($value)) {
                throw new CarveOptionError($name, 'not a boolean');
            }
            $o->{$name} = $value;

            return;
        }
        $o->set($name, $value);
    }

    /**
     * C2-X-075: the quote glyphs derived plain text writes; none while smart typography is off. A profile that degrades
     * smart punctuation keeps them, as 0.1 did.
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    public function textQuotes(): ?array
    {
        return $this->smartTypography ? $this->quotes : null;
    }

    /**
     * @param string $key
     *
     * @return string
     */
    public function label(string $key): string
    {
        return $this->labels[$key] ?? '';
    }

    /**
     * The labels as the `RenderHost` of an extension renderer reads them, defaults filled in.
     */
    public function typedLabels(): Labels
    {
        return (new OptionArrays())->labelsOf($this->labels);
    }
}
