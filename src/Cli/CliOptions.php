<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use BackedEnum;
use Closure;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\CodeBlockRenderer;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\OptionDefault;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\Platform;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\RenderMode;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\RuleState;
use MarkupCarve\Carve\Generated\Option\Social;
use MarkupCarve\Carve\Generated\Option\SoftBreak;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Option\UrlPolicy;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Include\ResolverBridge;
use MarkupCarve\Carve\Options;

/**
 * The option array of a CLI call as the typed options and render host of `Carve`. The array is validated first with
 * the stages of the call, so a refused option reads as it did through the array entry.
 *
 * @internal
 */
final class CliOptions
{
    /**
     * The stages each kind of call reads options for.
     *
     * @var array<string>
     */
    public const PARSE = ['parse', 'resolve'];

    /**
     * @var array<string>
     */
    public const RENDER = ['parse', 'resolve', 'render'];

    /**
     * @var array<string>
     */
    public const LINT = ['parse', 'resolve', 'lint'];

    /**
     * @var array<string>
     */
    public const FORMAT = ['format'];

    public readonly TypedOptions $options;

    public readonly ?PhpRender $host;

    /**
     * @param array<string, mixed> $raw
     * @param array<string>|null $stages Null when the caller has checked the options against its stages already.
     */
    public function __construct(private array $raw, ?array $stages)
    {
        if (in_array('lint', $stages ?? [], true)) {
            $this->lintChecks();
        }
        $this->expandExtensions();
        $validated = Options::from($this->raw, $stages);
        $this->options = $this->typed($validated);
        $this->host = isset($this->raw['xhtml']) || isset($this->raw['stripAuthoredStyle'])
            ? new PhpRender($validated->xhtml, $validated->stripAuthoredStyle)
            : null;
    }

    /**
     * Each option the array sets, in its typed form; the extensions as the validated definitions.
     */
    private function typed(Options $validated): TypedOptions
    {
        return new TypedOptions(
            adapter: $this->enum('adapter', Adapter::class),
            alignTables: $this->bool('alignTables'),
            allowLosses: $this->strings('allowLosses'),
            codeBlockRenderer: $this->codeBlockRenderer(),
            extensions: isset($this->raw['extensions']) ? array_values($validated->extensions) : OptionDefault::Unset,
            headingIds: $this->enum('headingIds', HeadingIds::class),
            headingShift: $this->int('headingShift'),
            includes: $this->includes(),
            labels: $this->stringMap('labels'),
            listTable: $this->bool('listTable'),
            maxLosses: $this->int('maxLosses'),
            maxNodes: array_key_exists('maxNodes', $this->raw) && $this->raw['maxNodes'] === null ? null : $this->int('maxNodes'),
            mode: $this->enum('mode', RenderMode::class),
            normalize: $this->bool('normalize'),
            platforms: $this->platforms(),
            profile: $this->enum('profile', RenderProfile::class),
            rawHtml: $this->bool('rawHtml'),
            renderers: $this->renderers(),
            roundtrip: $this->bool('roundtrip'),
            rules: $this->rules(),
            sections: $this->bool('sections'),
            smartTypography: $this->bool('smartTypography'),
            social: $this->social(),
            softBreak: $this->enum('softBreak', SoftBreak::class),
            sourceLines: $this->bool('sourceLines'),
            strictLosses: $this->bool('strictLosses'),
            symbols: $this->stringMap('symbols'),
            upgrade: $this->bool('upgrade'),
            urlPolicy: $this->urlPolicy(),
            xrefDisplay: $this->bool('xrefDisplay'),
            idPrefix: is_string($this->raw['idPrefix'] ?? null) ? $this->raw['idPrefix'] : OptionDefault::Unset,
        );
    }

    /**
     * C2-W-109: lint checks its own options first, with its own wording, as its array entry does.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function lintChecks(): void
    {
        $platforms = $this->raw['platforms'] ?? null;
        $known = is_array($platforms) && array_is_list($platforms)
            && array_filter($platforms, static fn ($platform): bool => $platform !== Platform::Github->value) === [];
        if ($platforms !== null && !$known) {
            throw new CarveOptionError('platforms', 'not a list of supported platform names');
        }
        if (isset($this->raw['upgrade']) && !is_bool($this->raw['upgrade'])) {
            throw new CarveOptionError('upgrade', 'not a boolean');
        }
        $rules = $this->raw['rules'] ?? null;
        if ($rules === null) {
            return;
        }
        if (!is_array($rules) || ($rules !== [] && array_is_list($rules))) {
            throw new CarveOptionError('rules', 'not a map');
        }
        foreach ($rules as $name => $value) {
            if (!isset(Tables::LINT_CATALOG[$name]) || !is_string($value) || RuleState::tryFrom($value) === null) {
                throw new CarveOptionError('rules', 'invalid rule ' . $name);
            }
        }
    }

    /**
     * Providers give their definitions, and a listed `carve.cite` takes the mode of a standard cite renderer (C2-X-058).
     */
    private function expandExtensions(): void
    {
        $extensions = $this->raw['extensions'] ?? null;
        if (!is_array($extensions)) {
            return;
        }
        $cite = $this->citeMode();
        $list = [];
        foreach ($extensions as $item) {
            if ($item === Citations::CITE && $cite !== null) {
                array_push($list, ...Citations::standardDefinitions($cite));
            } elseif ($item instanceof ExtensionProvider) {
                array_push($list, ...array_values($item->definitions()));
            } else {
                $list[] = $item;
            }
        }
        $this->raw['extensions'] = $list;
    }

    private function citeMode(): ?CitationMode
    {
        $renderer = $this->map('renderers')[Citations::CITE] ?? null;
        if ($renderer === 'standard') {
            return CitationMode::Numbered;
        }
        $mode = is_array($renderer) && array_keys($renderer) === ['standard'] && is_array($renderer['standard'])
            && array_keys($renderer['standard']) === ['mode'] ? $renderer['standard']['mode'] : null;

        return is_string($mode) ? CitationMode::tryFrom($mode) : null;
    }

    /**
     * @template T of \BackedEnum
     *
     * @param string $name
     * @param class-string<T> $enum
     *
     * @return T|\MarkupCarve\Carve\Generated\Option\OptionDefault
     */
    private function enum(string $name, string $enum): BackedEnum|OptionDefault
    {
        $value = $this->raw[$name] ?? null;

        return is_string($value) ? $enum::from($value) : OptionDefault::Unset;
    }

    private function bool(string $name): OptionDefault|bool
    {
        $value = $this->raw[$name] ?? null;

        return is_bool($value) ? $value : OptionDefault::Unset;
    }

    private function int(string $name): OptionDefault|int
    {
        $value = $this->raw[$name] ?? null;

        return is_int($value) ? $value : OptionDefault::Unset;
    }

    /**
     * The array an option holds, or an empty one.
     *
     * @return array<array-key, mixed>
     */
    private function map(string $name): array
    {
        $value = $this->raw[$name] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * @return list<string>|\MarkupCarve\Carve\Generated\Option\OptionDefault
     */
    private function strings(string $name): OptionDefault|array
    {
        if (!isset($this->raw[$name])) {
            return OptionDefault::Unset;
        }

        return array_values(array_filter($this->map($name), is_string(...)));
    }

    /**
     * @return \MarkupCarve\Carve\Generated\Option\OptionDefault|array<string, string>
     */
    private function stringMap(string $name): OptionDefault|array
    {
        if (!isset($this->raw[$name])) {
            return OptionDefault::Unset;
        }
        $out = [];
        foreach ($this->map($name) as $key => $value) {
            if (is_string($value)) {
                $out[(string)$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @return list<\MarkupCarve\Carve\Generated\Option\Platform>|\MarkupCarve\Carve\Generated\Option\OptionDefault
     */
    private function platforms(): OptionDefault|array
    {
        $names = $this->strings('platforms');

        return $names === OptionDefault::Unset ? $names : array_map(Platform::from(...), $names);
    }

    /**
     * @return \MarkupCarve\Carve\Generated\Option\OptionDefault|array<string, \MarkupCarve\Carve\Generated\Option\RuleState>
     */
    private function rules(): OptionDefault|array
    {
        $states = $this->stringMap('rules');

        return $states === OptionDefault::Unset ? $states : array_map(RuleState::from(...), $states);
    }

    private function codeBlockRenderer(): CodeBlockRenderer|Closure|OptionDefault|null
    {
        if (!array_key_exists('codeBlockRenderer', $this->raw)) {
            return OptionDefault::Unset;
        }
        $value = $this->raw['codeBlockRenderer'];

        return $value instanceof CodeBlockRenderer || $value instanceof Closure ? $value : null;
    }

    private function renderers(): Renderers|OptionDefault
    {
        if (!isset($this->raw['renderers'])) {
            return OptionDefault::Unset;
        }
        $byName = [];
        foreach ($this->map('renderers') as $name => $renderer) {
            if ($renderer instanceof NodeRenderer || $renderer instanceof Closure) {
                $byName[(string)$name] = $renderer;

                continue;
            }
            $setting = is_array($renderer) && is_array($renderer['standard'] ?? null) ? $renderer['standard'] : [];
            $mode = $setting['mode'] ?? null;
            $locale = $setting['locale'] ?? null;
            $byName[(string)$name] = new StandardRenderer(is_string($mode) ? $mode : null, is_string($locale) ? $locale : null);
        }

        return new Renderers($byName);
    }

    /**
     * The array resolver of the CLI behind the typed resolver contract.
     */
    private function includes(): Includes|OptionDefault|null
    {
        if (!array_key_exists('includes', $this->raw)) {
            return OptionDefault::Unset;
        }
        $value = $this->map('includes');
        $resolver = $value['resolver'] ?? null;
        if (!$resolver instanceof Closure) {
            return null;
        }
        $bridge = new ResolverBridge();
        $count = static fn (string $key): ?int => is_int($value[$key] ?? null) ? $value[$key] : null;
        $answer = static function (IncludeRequest $request) use ($bridge, $resolver): IncludeResponse {
            $fields = [];
            foreach ((array)$resolver($bridge->requestArray($request)) as $key => $field) {
                if (is_string($field)) {
                    $fields[(string)$key] = $field;
                }
            }

            return $bridge->response($fields);
        };

        return new Includes(
            $answer,
            is_string($value['file'] ?? null) ? $value['file'] : null,
            $count('depth'),
            $count('bytes'),
            $count('maxDiagnostics'),
        );
    }

    /**
     * A command line gives no resolver closures, so only the templates and the context carry over.
     */
    private function social(): Social|OptionDefault|null
    {
        if (!array_key_exists('social', $this->raw)) {
            return OptionDefault::Unset;
        }
        if (!is_array($this->raw['social'])) {
            return null;
        }
        $value = $this->map('social');
        $string = static fn (string $key): ?string => is_string($value[$key] ?? null) ? $value[$key] : null;

        return new Social(
            $string('mentionUrl'),
            $string('tagUrl'),
            null,
            null,
            array_key_exists('context', $value)
                ? new JsonValue((string)json_encode($value['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                : null,
        );
    }

    private function urlPolicy(): UrlPolicy|OptionDefault
    {
        if (!isset($this->raw['urlPolicy'])) {
            return OptionDefault::Unset;
        }
        $value = $this->map('urlPolicy');
        $allow = is_array($value['allow'] ?? null) ? array_values(array_filter($value['allow'], is_string(...))) : null;
        $deny = is_array($value['deny'] ?? null) ? array_values(array_filter($value['deny'], is_string(...))) : null;

        return new UrlPolicy($allow, $deny);
    }
}
